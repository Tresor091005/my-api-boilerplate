<?php

declare(strict_types=1);

namespace Lahatre\Sale\Services;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Lahatre\Catalog\Contracts\CatalogInterface;
use Lahatre\Inventory\Contracts\InventoryInterface;
use Lahatre\Inventory\Enums\DeductionStrategy;
use Lahatre\Inventory\Enums\MovementType;
use Lahatre\Inventory\Enums\TransactionType;
use Lahatre\Inventory\Exceptions\InsufficientStockException;
use Lahatre\Inventory\Models\InventoryMovement;
use Lahatre\Master\Contracts\MasterInterface;
use Lahatre\Sale\Data\SaleLineData;
use Lahatre\Sale\Data\SaleLineSourceData;
use Lahatre\Sale\Enums\FulfillmentStatus;
use Lahatre\Sale\Enums\SaleMode;
use Lahatre\Sale\Exceptions\SaleException;
use Lahatre\Sale\Models\FulfillmentLine;
use Lahatre\Sale\Models\Sale;
use Lahatre\Sale\Models\SaleLine;
use Lahatre\Sale\Models\SaleLinePreferredSource;
use Lahatre\Sale\Models\SaleLineSource;

/**
 * Where the goods of a sale's lines leave from. Assumes the caller's
 * transaction; reads are done once for all lines.
 *
 * @phpstan-type SourcedLine array{index: int, label: string, catalog_item_id: string, quantity: int, sources: Collection<int, SaleLineSourceData>, preferred_sources: Collection<int, SaleLineSourceData>}
 * @phpstan-type StockTransaction array{payload: array<string, mixed>, error_key_map: array<string, string>, movements: list<array{line: SaleLine, stock_location_id: string}>}
 */
final readonly class SaleSourceService
{
    public function __construct(
        private CatalogInterface $catalogInterface,
        private InventoryInterface $inventoryInterface,
        private MasterInterface $masterInterface,
    ) {}

    /**
     * Checks the sources and preferred sources sent with a draft before anything is written. A
     * draft may leave part of a line unsourced; validation asks for the rest.
     *
     * @param  Collection<int, SaleLineData>  $lines
     * @param  list<array{item_sku: string, display_unit_code: string}>  $draftLines  in the same order
     *
     * @throws SaleException If the mode refuses sources or preferred sources, an item does not track stock, a warehouse is unavailable, or a line's sources exceed its quantity.
     */
    public function assertDraftSources(SaleMode $mode, Collection $lines, array $draftLines, string $organizationId): void
    {
        $flow = $mode->flow();
        $sourcedLines = $lines->values()->map(fn (SaleLineData $line, int $index): array => [
            'index'             => $index,
            'label'             => self::label($draftLines[$index]['item_sku'], $draftLines[$index]['display_unit_code']),
            'catalog_item_id'   => $line->catalogItemId,
            'quantity'          => $line->quantity,
            'sources'           => $line->sources,
            'preferred_sources' => $line->preferredSources,
        ]);

        $withSources = $sourcedLines->filter(fn (array $line): bool => $line['sources']->isNotEmpty());
        if (!$flow->sellerWritesSources() && $withSources->isNotEmpty()) {
            throw SaleException::sourcesNotAccepted($mode->value, $withSources->pluck('label')->values()->all());
        }

        $withPreferred = $sourcedLines->filter(fn (array $line): bool => $line['preferred_sources']->isNotEmpty());
        if (!$flow->acceptsPreferredSources() && $withPreferred->isNotEmpty()) {
            throw SaleException::preferredSourcesNotAccepted($mode->value, $withPreferred->pluck('label')->values()->all());
        }

        $located = $withSources->merge($withPreferred);
        if ($located->isEmpty()) {
            return;
        }

        $this->assertSourcesUsable($located, $this->catalogInterface->trackedInventoryItems($organizationId, $located->pluck('catalog_item_id')));
        $this->assertWarehousesActive($located->flatMap(fn (array $line): Collection => $line['sources']->merge($line['preferred_sources'])->pluck('stockLocationId')), $organizationId);

        $overSourced = $withSources->filter(fn (array $line): bool => $line['sources']->sum('quantity') > $line['quantity']);
        if ($overSourced->isNotEmpty()) {
            throw SaleException::sourcesExceedLines($overSourced->pluck('label')->values()->all());
        }

        $overPreferred = $withPreferred->filter(fn (array $line): bool => $line['preferred_sources']->sum('quantity') > $line['quantity']);
        if ($overPreferred->isNotEmpty()) {
            throw SaleException::preferredSourcesExceedLines($overPreferred->pluck('label')->values()->all());
        }
    }

    /**
     * Writes the sources and preferred sources of a draft's new lines.
     *
     * @param  list<string>  $lineIds  the id of each line, in the order of `$lines`
     * @param  Collection<int, SaleLineData>  $lines
     */
    public function insertDraftSources(Sale $sale, array $lineIds, Collection $lines): void
    {
        $sources = [];
        $preferredSources = [];

        foreach ($lines->values() as $index => $line) {
            foreach ($line->sources as $source) {
                $sources[] = $this->row($sale, $lineIds[$index], $line->unitCode, $source) + ['delivered_quantity' => 0];
            }
            foreach ($line->preferredSources as $source) {
                $preferredSources[] = $this->row($sale, $lineIds[$index], $line->unitCode, $source);
            }
        }

        if ($sources !== []) {
            SaleLineSource::query()->insert($sources);
        }
        if ($preferredSources !== []) {
            SaleLinePreferredSource::query()->insert($preferredSources);
        }
    }

    /**
     * Replaces the sources of the lines sent, whole: each line's new sources add up to its quantity.
     * The stock check that always follows leaves inventory to refuse an inactive warehouse, so a
     * closed one may keep what was delivered or is held there.
     *
     * @param  Collection<int, SaleLine>  $lines  the sale's lines with their sources
     * @param  Collection<string, Collection<int, SaleLineSourceData>>  $newSources  keyed by line id
     * @param  Collection<string, int>  $delivered  what each source keeps as delivered, keyed by "{line id}:{stock location id}"
     *
     * @throws SaleException If an item does not track stock, a warehouse is unavailable, or a line's sources do not add up to its quantity.
     */
    public function replaceSources(Sale $sale, Collection $lines, Collection $newSources, string $organizationId, ?Collection $delivered = null): void
    {
        $changedLines = $lines->filter(fn (SaleLine $line): bool => $newSources->has($line->id))->values();
        $sourcedLines = $changedLines->map(fn (SaleLine $line, int $index): array => [
            'index'             => $index,
            'label'             => self::label($line->item_sku, $line->display_unit_code),
            'catalog_item_id'   => $line->catalog_item_id,
            'quantity'          => $this->soldQuantity($line, $line->quantity),
            'sources'           => $newSources->get($line->id) ?? $this->noSources(),
            'preferred_sources' => $this->noSources(),
        ]);
        $tracked = $this->stockItems($changedLines, $organizationId);
        $this->assertSourcesUsable($sourcedLines, $tracked);

        $incomplete = $sourcedLines->filter(fn (array $line): bool => $tracked->has($line['catalog_item_id']) && $line['sources']->sum('quantity') !== $line['quantity']);
        if ($incomplete->isNotEmpty()) {
            throw SaleException::sourcesIncomplete($sale->number, $incomplete->pluck('label')->values()->all());
        }

        SaleLineSource::query()
            ->where('organization_id', $organizationId)
            ->whereIn('sale_line_id', $changedLines->pluck('id'))
            ->delete();
        SaleLineSource::query()->insert($changedLines->flatMap(fn (SaleLine $line): array => $newSources->get($line->id)
            ->map(fn (SaleLineSourceData $source): array => $this->row($sale, $line->id, $line->display_unit_code, $source) + [
                'delivered_quantity' => $delivered?->get("{$line->id}:{$source->stockLocationId}") ?? 0,
            ])
            ->all())->all());
    }

    /**
     * Before an approval, or after the sources changed: a mode whose seller commits the sources
     * needs every tracked line wholly sourced, and the stock to cover them now. Nothing moves.
     *
     * @throws SaleException If an item no longer tracks stock, a line is not wholly sourced, a warehouse is unavailable, or the stock is short.
     */
    public function assertSourcesCoverSale(Sale $sale, string $organizationId): void
    {
        $type = $sale->mode->flow()->confirmationTransactionType();
        if (!$sale->mode->flow()->sellerWritesSources() || $type === null) {
            return;
        }

        $lines = $this->linesWithSources($sale, $organizationId);
        $tracked = $this->stockItems($lines, $organizationId);
        $this->assertLinesSourced($sale, $lines, $tracked);

        $transaction = $this->transaction($sale, $lines, $tracked, $type, "sale:{$sale->id}:preview", $organizationId);
        if ($transaction === null) {
            return;
        }

        try {
            $this->inventoryInterface->previewTransaction($transaction['payload'], $transaction['error_key_map']);
        } catch (InsufficientStockException $shortage) {
            throw $this->stockShort($sale, $transaction, $shortage);
        }
    }

    /**
     * At confirmation, each line keeps for good whether its item tracks its stock: the item may
     * change later, the sale goes on as it was made. An item that changed since the approval leaves
     * its line without the sources it needs, or with sources it cannot use.
     *
     * @throws SaleException If the mode's seller commits the sources and a line's no longer fit its item.
     */
    public function keepStockTracking(Sale $sale, string $organizationId): void
    {
        $lines = $this->linesWithSources($sale, $organizationId);
        $tracked = $this->stockItems($lines, $organizationId);
        if ($sale->mode->flow()->sellerWritesSources()) {
            $this->assertLinesSourced($sale, $lines, $tracked);
        }

        foreach ($lines->groupBy(fn (SaleLine $line): int => (int) $tracked->has($line->catalog_item_id)) as $isStockTracked => $group) {
            SaleLine::query()
                ->where('organization_id', $organizationId)
                ->whereIn('id', $group->pluck('id'))
                ->update(['is_stock_tracked' => (bool) $isStockTracked]);
        }
    }

    /**
     * The items of the lines whose goods move stock: sold while tracking it, and still tracking it.
     * Before confirmation, only the item as it is now counts.
     *
     * @param  Collection<array-key, SaleLine>  $lines
     * @return Collection<string, string> inventory item ids keyed by catalog item id
     */
    public function stockItems(Collection $lines, string $organizationId): Collection
    {
        return $this->catalogInterface->trackedInventoryItems(
            $organizationId,
            $lines->reject(fn (SaleLine $line): bool => $line->is_stock_tracked === false)->pluck('catalog_item_id'),
        );
    }

    /**
     * @param  Collection<int, SaleLine>  $lines  with their sources
     * @param  Collection<string, string>  $tracked
     *
     * @throws SaleException If a line that moves no stock has sources, or one that does is not wholly sourced.
     */
    private function assertLinesSourced(Sale $sale, Collection $lines, Collection $tracked): void
    {
        $untracked = $lines->filter(fn (SaleLine $line): bool => $line->sources->isNotEmpty() && !$tracked->has($line->catalog_item_id));
        if ($untracked->isNotEmpty()) {
            throw SaleException::sourcesOnUntrackedItems($this->labels($untracked));
        }

        $incomplete = $lines->filter(fn (SaleLine $line): bool => $tracked->has($line->catalog_item_id) && $line->sources->sum('quantity') !== $line->quantity);
        if ($incomplete->isNotEmpty()) {
            throw SaleException::sourcesIncomplete($sale->number, $this->labels($incomplete));
        }
    }

    /**
     * Runs the transaction confirmation takes from the sources, under the sale's reference.
     *
     * @throws SaleException If a warehouse is unavailable or the stock is short.
     */
    public function recordConfirmation(Sale $sale, TransactionType $type, string $transitionId, string $organizationId): void
    {
        $lines = $this->linesWithSources($sale, $organizationId);
        $tracked = $this->stockItems($lines, $organizationId);

        $this->record($sale, $this->transaction($sale, $lines, $tracked, $type, "sale:{$sale->id}:confirm", $organizationId, metadata: ['sale_transition_id' => $transitionId]));
    }

    /**
     * On an active sale that blocked its goods: replaces the sources of the lines sent while keeping
     * what each source delivered or a ready fulfillment holds there, releases the rest of what the
     * sale blocks and blocks the free part of the new sources, all at once.
     *
     * @param  Collection<int, SaleLine>  $lines  the sale's lines with their sources
     * @param  Collection<string, Collection<int, SaleLineSourceData>>  $newSources  keyed by line id
     *
     * @throws SaleException If a delivered or ready part would be dropped, the new sources are refused, or the stock is short.
     */
    public function replaceHeldSources(Sale $sale, Collection $lines, Collection $newSources, string $transitionId, string $organizationId): void
    {
        $held = $this->heldByReadyFulfillments($sale, $organizationId)['by_source'];
        $committed = fn (SaleLine $line, SaleLineSource $source): int => $source->delivered_quantity + ($held["{$line->id}:{$source->stock_location_id}"] ?? 0);

        $dropped = $lines->filter(fn (SaleLine $line): bool => $newSources->has($line->id) && $line->sources->contains(
            fn (SaleLineSource $source): bool => $committed($line, $source) > 0
                && $this->baseQuantity($line, (int) $newSources->get($line->id)->firstWhere('stockLocationId', $source->stock_location_id)?->quantity) < $committed($line, $source),
        ));
        if ($dropped->isNotEmpty()) {
            throw SaleException::committedSourcesDropped($sale->number, $this->labels($dropped));
        }

        // what ready fulfillments hold stays blocked as it is: only the free part moves
        $tracked = $this->stockItems($lines, $organizationId);
        $release = $this->transaction($sale, $lines, $tracked, TransactionType::Release, "sale:{$sale->id}:sources:{$transitionId}:release", $organizationId, $held, ['sale_transition_id' => $transitionId]);
        if ($release !== null) {
            $this->record($sale, $release);
        }

        $delivered = $lines->flatMap(fn (SaleLine $line): Collection => $line->sources->mapWithKeys(
            fn (SaleLineSource $source): array => ["{$line->id}:{$source->stock_location_id}" => $source->delivered_quantity],
        ));
        $this->replaceSources($sale, $lines, $newSources, $organizationId, $delivered);

        $lines = $this->linesWithSources($sale, $organizationId);
        $block = $this->transaction($sale, $lines, $tracked, TransactionType::Block, "sale:{$sale->id}:sources:{$transitionId}:block", $organizationId, $held, ['sale_transition_id' => $transitionId]);
        if ($block !== null) {
            $this->record($sale, $block);
        }
    }

    /**
     * Raises the quantity of the sources given, writing those the lines do not have yet.
     *
     * @param  Collection<array-key, array{sale_line_id: string, stock_location_id: string, quantity: int}>  $rows
     */
    public function addToSources(Collection $rows, string $organizationId): void
    {
        SaleLineSource::query()->upsert(
            $rows->groupBy(fn (array $row): string => "{$row['sale_line_id']}:{$row['stock_location_id']}")
                ->map(fn (Collection $rows): array => [
                    ...$rows->first(),
                    'id'                 => (string) Str::uuid7(),
                    'organization_id'    => $organizationId,
                    'quantity'           => (int) $rows->sum('quantity'),
                    'delivered_quantity' => 0,
                ])->values()->all(),
            ['organization_id', 'sale_line_id', 'stock_location_id'],
            ['quantity' => DB::raw('sale_line_sources.quantity + excluded.quantity')],
        );
    }

    /**
     * Goods set aside again for the sale are in other lots than those the seller named: these join
     * the lots of their source, so it still covers what the sale holds. A source naming none takes any.
     *
     * @param  Collection<array-key, SaleLine>  $lines  with their sources
     * @param  array<string, list<string>>  $newLots  stock ids keyed by "{line id}:{stock location id}"
     */
    public function nameNewLots(Collection $lines, array $newLots, string $organizationId): void
    {
        $bindings = [];
        foreach ($lines->flatMap(fn (SaleLine $line): Collection => $line->sources) as $source) {
            $added = $newLots["{$source->sale_line_id}:{$source->stock_location_id}"] ?? [];
            if ($source->stock_ids !== null && $added !== []) {
                $bindings[] = $source->id;
                $bindings[] = json_encode(array_values(array_unique([...$source->stock_ids, ...$added])), JSON_THROW_ON_ERROR);
            }
        }

        if ($bindings === []) {
            return;
        }

        $values = implode(', ', array_fill(0, intdiv(count($bindings), 2), '(?::uuid, ?::jsonb)'));

        DB::update(
            "UPDATE sale_line_sources SET stock_ids = named.stock_ids, updated_at = ? FROM (VALUES {$values}) AS named(id, stock_ids) WHERE sale_line_sources.organization_id = ? AND sale_line_sources.id = named.id",
            [now(), ...$bindings, $organizationId],
        );
    }

    /**
     * Blocks or frees, for the sale, the lots of these movements and no other.
     *
     * @param  Collection<int, InventoryMovement>  $movements  one per lot
     * @param  Collection<string, int>  $quantities  in the base unit, keyed by stock id
     * @param  array<string, string>  $metadata  the gesture the transaction comes from
     */
    public function moveLots(Sale $sale, TransactionType $type, string $idempotencyKey, Collection $movements, Collection $quantities, array $metadata): void
    {
        $this->inventoryInterface->recordTransaction([
            'idempotency_key'  => $idempotencyKey,
            'reference_type'   => $sale->getMorphClass(),
            'reference_id'     => $sale->id,
            'transaction_type' => $type,
            'metadata'         => $metadata,
            'movements'        => $movements->toBase()->map(fn (InventoryMovement $movement): array => [
                'item_id'     => $movement->item_id,
                'location_id' => $movement->location_id,
                'quantity'    => (string) $quantities->get($movement->stock_id),
                'unit_code'   => $movement->base_unit_code,
                'strategy'    => DeductionStrategy::Manual->value,
                'stock_ids'   => [$movement->stock_id],
                'metadata'    => $movement->metadata,
            ])->values()->all(),
        ], []);
    }

    /**
     * What the ready fulfillments of the sale hold, per line, and per line and warehouse.
     *
     * @return array{by_line: array<string, int>, by_source: array<string, int>} sources keyed by "{line id}:{stock location id}"
     */
    public function heldByReadyFulfillments(Sale $sale, string $organizationId, ?string $exceptFulfillmentId = null): array
    {
        $held = $this->readyFulfillmentLines($sale, $organizationId)
            ->when($exceptFulfillmentId, fn ($query, string $id) => $query->where('fulfillment_id', '!=', $id))
            ->get(['sale_line_id', 'stock_location_id', 'quantity']);
        $sums = fn (Collection $held, Closure $key): array => $held->groupBy($key)->map(fn (Collection $lines): int => (int) $lines->sum('quantity'))->all();

        return [
            'by_line'   => $sums($held, fn (FulfillmentLine $line): string => $line->sale_line_id),
            'by_source' => $sums($held->whereNotNull('stock_location_id'), fn (FulfillmentLine $line): string => "{$line->sale_line_id}:{$line->stock_location_id}"),
        ];
    }

    /**
     * What the ready fulfillments of the sale count on in the lots they name, of what the sale has
     * blocked there: no other gesture of the sale may take it. Each takes its lots in the order it
     * names them, the first made ready first.
     *
     * @return array<string, int> in the base unit, keyed by stock id
     */
    public function lotsNamedByReadyFulfillments(Sale $sale, string $organizationId, ?string $exceptFulfillmentId = null): array
    {
        $lines = $this->readyFulfillmentLines($sale, $organizationId)
            ->whereNotNull('stock_ids')
            ->with('fulfillment')
            ->get()
            ->sortBy(fn (FulfillmentLine $line): array => [$line->fulfillment?->ready_at, $line->id]);
        if ($lines->isEmpty()) {
            return [];
        }

        $left = $this->inventoryInterface->blockedQuantities($sale->getMorphClass(), $sale->id, $lines->flatMap(fn (FulfillmentLine $line): array => $line->stock_ids ?? [])->unique()->values()->all())->all();
        $named = [];
        foreach ($lines as $line) {
            $wanted = $line->quantity;
            foreach ($line->stock_ids ?? [] as $stockId) {
                $taken = min($wanted, $left[$stockId] ?? 0);
                if ($taken === 0) {
                    continue;
                }

                $wanted -= $taken;
                $left[$stockId] -= $taken;
                // the one left out still takes its turn, or the next ones would seem to need its lots
                if ($line->fulfillment_id !== $exceptFulfillmentId) {
                    $named[$stockId] = ($named[$stockId] ?? 0) + $taken;
                }
            }
        }

        return $named;
    }

    /** @return Builder<FulfillmentLine> */
    private function readyFulfillmentLines(Sale $sale, string $organizationId): Builder
    {
        return FulfillmentLine::query()
            ->where('sale_fulfillment_lines.organization_id', $organizationId)
            ->whereExists(fn ($query) => $query->from('sale_fulfillments')
                ->where('sale_fulfillments.organization_id', $organizationId)
                ->whereColumn('sale_fulfillments.id', 'sale_fulfillment_lines.fulfillment_id')
                ->where('sale_fulfillments.sale_id', $sale->id)
                ->where('sale_fulfillments.status', FulfillmentStatus::Ready->value));
    }

    /**
     * @param  StockTransaction|null  $transaction
     *
     * @throws SaleException If the stock is short.
     */
    private function record(Sale $sale, ?array $transaction): void
    {
        if ($transaction === null) {
            return;
        }

        try {
            $this->inventoryInterface->recordTransaction($transaction['payload'], [], $transaction['error_key_map']);
        } catch (InsufficientStockException $shortage) {
            throw $this->stockShort($sale, $transaction, $shortage);
        }
    }

    /**
     * The sale's lines in order, each with its sources.
     *
     * @return Collection<int, SaleLine>
     */
    public function linesWithSources(Sale $sale, string $organizationId): Collection
    {
        return SaleLine::query()
            ->where('organization_id', $organizationId)
            ->where('sale_id', $sale->id)
            ->orderBy('position')
            ->with('sources')
            ->get();
    }

    /**
     * One movement per source with something left to deliver, its quantity in the unit the line is
     * sold in; inventory's field errors are pointed at `lines.*.sources.*`. A release leaves the lots
     * ready fulfillments name.
     *
     * @param  Collection<int, SaleLine>  $lines  with their sources
     * @param  Collection<string, string>  $tracked  inventory item ids keyed by catalog item id
     * @param  array<string, int>  $kept  what stays out of the movement, keyed by "{line id}:{stock location id}"
     * @param  array<string, string>  $metadata  the gesture the transaction comes from
     *
     * @throws SaleException If a warehouse is unavailable.
     *
     * @return StockTransaction|null null when nothing is left to move
     */
    public function transaction(Sale $sale, Collection $lines, Collection $tracked, TransactionType $type, string $idempotencyKey, string $organizationId, array $kept = [], array $metadata = []): ?array
    {
        $locations = $this->inventoryLocations($lines->flatMap(fn (SaleLine $line): Collection => $line->sources->pluck('stock_location_id')), $organizationId);
        $leaveBlocked = $type === TransactionType::Release ? $this->lotsNamedByReadyFulfillments($sale, $organizationId) : [];
        $movements = [];
        $sources = [];
        $errorKeyMap = [];

        foreach ($lines->values() as $lineIndex => $line) {
            foreach ($line->sources->values() as $sourceIndex => $source) {
                $left = $source->quantity - $source->delivered_quantity - ($kept["{$line->id}:{$source->stock_location_id}"] ?? 0);
                if ($left <= 0 || !$tracked->has($line->catalog_item_id)) {
                    continue;
                }

                $movementIndex = count($movements);
                $movements[] = [
                    'item_id'     => $tracked->get($line->catalog_item_id),
                    'location_id' => $locations->get($source->stock_location_id),
                    'quantity'    => $this->masterInterface->convertUnitFromBase((string) $left, $line->display_unit_code)['amount'],
                    'unit_code'   => $line->display_unit_code,
                    ...($type === TransactionType::Out ? ['type' => MovementType::Out->value] : []),
                    ...($source->stock_ids === null ? [] : ['strategy' => DeductionStrategy::Manual->value, 'stock_ids' => $source->stock_ids]),
                    ...($leaveBlocked === [] ? [] : ['leave_blocked' => $leaveBlocked]),
                ];
                $sources[] = ['line' => $line, 'stock_location_id' => $source->stock_location_id];

                $path = "lines.{$lineIndex}.sources.{$sourceIndex}";
                foreach (['quantity' => 'quantity', 'location_id' => 'stock_location_id', 'stock_ids' => 'stock_ids', 'strategy' => 'stock_ids'] as $field => $target) {
                    $errorKeyMap["movements.{$movementIndex}.{$field}"] = "{$path}.{$target}";
                }
                $errorKeyMap["movements.{$movementIndex}.item_id"] = "lines.{$lineIndex}.catalog_item_id";
            }
        }

        if ($movements === []) {
            return null;
        }

        return [
            'payload' => [
                'idempotency_key' => $idempotencyKey,
                ...($metadata === [] ? [] : ['metadata' => $metadata]),
                'reference_type'   => $sale->getMorphClass(),
                'reference_id'     => $sale->id,
                'transaction_type' => $type,
                'movements'        => $movements,
            ],
            'error_key_map' => $errorKeyMap,
            'movements'     => $sources,
        ];
    }

    /**
     * Names each shortage by its line and warehouse rather than by inventory's movement index.
     * Fulfillments build their own transactions in the same shape.
     *
     * @param  StockTransaction  $transaction
     */
    public function stockShort(Sale $sale, array $transaction, InsufficientStockException $shortage): SaleException
    {
        return SaleException::stockShort($sale->number, array_values(array_map(function (array $shortage) use ($transaction): array {
            $movement = $transaction['movements'][(int) $shortage['movement']];

            return [
                'position'          => $movement['line']->position,
                'item'              => self::label($movement['line']->item_sku, $movement['line']->display_unit_code),
                'stock_location_id' => $movement['stock_location_id'],
                'requested'         => $shortage['requested'],
                'available'         => $shortage['available'],
                'unit_code'         => $shortage['unit_code'],
                'blocked'           => $shortage['blocked'],
            ];
        }, $shortage->shortages())));
    }

    /**
     * Translates warehouses for an inventory transaction; inventory refuses an inactive one itself,
     * on the field the error key map names.
     *
     * @param  Collection<int, string>  $stockLocationIds
     *
     * @throws SaleException If a warehouse is deleted or unknown.
     *
     * @return Collection<string, string> inventory location ids keyed by stock location id
     */
    public function inventoryLocations(Collection $stockLocationIds, string $organizationId): Collection
    {
        $stockLocationIds = $stockLocationIds->unique()->values();
        $locations = $this->catalogInterface->inventoryLocations($organizationId, $stockLocationIds);
        $this->assertWarehousesFound($stockLocationIds, $locations);

        return $locations;
    }

    /**
     * For a draft, where no inventory transaction runs yet to refuse them.
     *
     * @param  Collection<int, string>  $stockLocationIds
     *
     * @throws SaleException If a warehouse is deleted, unknown or inactive.
     */
    public function assertWarehousesActive(Collection $stockLocationIds, string $organizationId): void
    {
        $stockLocationIds = $stockLocationIds->unique()->values();
        $this->assertWarehousesFound($stockLocationIds, $this->catalogInterface->activeInventoryLocations($organizationId, $stockLocationIds));
    }

    /**
     * @param  Collection<int, string>  $stockLocationIds
     * @param  Collection<string, string>  $locations
     *
     * @throws SaleException
     */
    private function assertWarehousesFound(Collection $stockLocationIds, Collection $locations): void
    {
        $unavailable = $stockLocationIds->reject(fn (string $id): bool => $locations->has($id))->values()->all();

        if ($unavailable !== []) {
            throw SaleException::warehousesUnavailable($unavailable);
        }
    }

    /**
     * @param  Collection<int, SourcedLine>  $sourcedLines
     * @param  Collection<string, string>  $tracked
     *
     * @throws SaleException If a line that moves no stock has sources.
     */
    private function assertSourcesUsable(Collection $sourcedLines, Collection $tracked): void
    {
        $untracked = $sourcedLines
            ->filter(fn (array $line): bool => $line['sources']->isNotEmpty() || $line['preferred_sources']->isNotEmpty())
            ->reject(fn (array $line): bool => $tracked->has($line['catalog_item_id']));
        if ($untracked->isNotEmpty()) {
            throw SaleException::sourcesOnUntrackedItems($untracked->pluck('label')->values()->all());
        }
    }

    /** @return array<string, mixed> */
    private function row(Sale $sale, string $lineId, string $unitCode, SaleLineSourceData $source): array
    {
        $now = now();

        return [
            'id'                => (string) Str::uuid7(),
            'organization_id'   => $sale->organization_id,
            'sale_line_id'      => $lineId,
            'stock_location_id' => $source->stockLocationId,
            'quantity'          => (int) $this->masterInterface->convertUnitToBase((string) $source->quantity, $unitCode)['amount'],
            'stock_ids'         => $source->stockIds === null ? null : json_encode($source->stockIds, JSON_THROW_ON_ERROR),
            'created_at'        => $now,
            'updated_at'        => $now,
        ];
    }

    public function baseQuantity(SaleLine $line, int $soldQuantity): int
    {
        return (int) $this->masterInterface->convertUnitToBase((string) $soldQuantity, $line->display_unit_code)['amount'];
    }

    private function soldQuantity(SaleLine $line, int $baseQuantity): int
    {
        return (int) $this->masterInterface->convertUnitFromBase((string) $baseQuantity, $line->display_unit_code)['amount'];
    }

    /**
     * @param  Collection<int, SaleLine>  $lines
     * @return list<string>
     */
    private function labels(Collection $lines): array
    {
        return $lines->map(fn (SaleLine $line): string => self::label($line->item_sku, $line->display_unit_code))->values()->all();
    }

    /** @return Collection<int, SaleLineSourceData> */
    private function noSources(): Collection
    {
        return new Collection;
    }

    public static function label(string $sku, string $unitCode): string
    {
        return "{$sku} ({$unitCode})";
    }
}
