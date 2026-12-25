<?php

declare(strict_types=1);

namespace Lahatre\Sale\Services;

use Illuminate\Support\Collection;
use Lahatre\Catalog\Contracts\CatalogInterface;
use Lahatre\Inventory\Contracts\InventoryInterface;
use Lahatre\Inventory\Enums\DeductionStrategy;
use Lahatre\Inventory\Enums\TransactionType;
use Lahatre\Inventory\Models\InventoryMovement;
use Lahatre\Inventory\Models\InventoryTransaction;
use Lahatre\Master\Contracts\MasterInterface;
use Lahatre\Sale\Exceptions\SaleException;
use Lahatre\Sale\Models\Sale;
use Lahatre\Sale\Models\SaleLine;
use Lahatre\Sale\Models\SaleLineSource;
use Lahatre\Sale\Models\SaleReturn;
use Lahatre\Sale\Models\SaleReturnLine;

/**
 * Returns of a sale that keeps what it owes blocked: the goods that come back are blocked for it,
 * and freed when the return is cancelled. Assumes the caller's transaction and its lock on the sale.
 */
final readonly class HeldReturnService
{
    public function __construct(
        private SaleSourceService $saleSourceService,
        private DeliveryCounterService $deliveryCounterService,
        private CatalogInterface $catalogInterface,
        private InventoryInterface $inventoryInterface,
        private MasterInterface $masterInterface,
    ) {}

    /**
     * Goods that come back to a warehouse their line does not have yet add a source to it.
     *
     * @param  Collection<int, SaleReturnLine>  $entering  the lines whose goods enter the stock
     *
     * @throws SaleException If a line would have more sources than it may.
     */
    public function assertSourcesFit(Sale $sale, Collection $entering, string $organizationId): void
    {
        $max = (int) config('child-limits.sale_line_sources.sale_line_id');
        $full = $this->saleSourceService->linesWithSources($sale, $organizationId)->filter(function (SaleLine $line) use ($entering, $max): bool {
            $added = $entering->where('sale_line_id', $line->id)->pluck('stock_location_id');

            return $added->isNotEmpty() && $line->sources->pluck('stock_location_id')->merge($added)->unique()->count() > $max;
        });

        if ($full->isNotEmpty()) {
            throw SaleException::returnSourcesFull($max, $this->labels($full));
        }
    }

    /**
     * Blocks for the sale the very lots that entered, and raises the source of the warehouse they
     * entered.
     *
     * @param  Collection<int, SaleReturnLine>  $lines
     * @param  InventoryTransaction  $in  with its movements
     */
    public function hold(Sale $sale, SaleReturn $return, Collection $lines, InventoryTransaction $in, string $organizationId): void
    {
        $this->moveLots($sale, $return, TransactionType::Block, 'complete:hold', $in->movements, $in->movements->pluck('quantity', 'stock_id'));
        $this->saleSourceService->addToSources($in->movements->toBase()->map(fn (InventoryMovement $movement): array => [
            ...$this->sourceOf($movement, $lines),
            'quantity' => $movement->quantity,
        ]), $organizationId);

        $newLots = $in->movements->toBase()
            ->groupBy(fn (InventoryMovement $movement): string => implode(':', $this->sourceOf($movement, $lines)))
            ->map(fn (Collection $movements): array => $movements->pluck('stock_id')->all())
            ->all();
        $this->saleSourceService->nameNewLots($this->saleSourceService->linesWithSources($sale, $organizationId), $newLots, $organizationId);
    }

    /**
     * Frees what the sale still holds of the lots that entered.
     *
     * @param  Collection<int, SaleReturnLine>  $lines
     * @param  Collection<int, InventoryMovement>  $entered  what the return brought in
     * @param  Collection<string, int>  $blocked  what the sale holds of these lots, keyed by stock id
     *
     * @throws SaleException If a ready fulfillment or another line of the sale holds them.
     */
    public function releaseLots(Sale $sale, SaleReturn $return, Collection $lines, Collection $entered, Collection $blocked, string $organizationId): void
    {
        $entered = $entered->filter(fn (InventoryMovement $movement): bool => $blocked->has($movement->stock_id));
        if ($entered->isEmpty()) {
            return;
        }

        $freed = $entered->toBase()->map(fn (InventoryMovement $movement): array => [
            ...$this->sourceOf($movement, $lines),
            'stock_id'        => $movement->stock_id,
            'delivered'       => 0,
            'source_quantity' => $blocked->get($movement->stock_id),
        ])->values();
        $this->assertHeldByNothingElse($sale, $return, $freed, $organizationId);

        $this->moveLots($sale, $return, TransactionType::Release, 'cancel:release_lots', $entered, $blocked);
        $this->deliveryCounterService->uncount($sale, $freed->all(), $organizationId);
    }

    /**
     * Frees what the sources of the lines hold beyond what the sale still owes: in the warehouses of
     * the return first, then where the line holds the most. What a ready fulfillment holds stays.
     *
     * @param  Collection<int, SaleReturnLine>  $lines
     */
    public function releaseSurplus(Sale $sale, SaleReturn $return, Collection $lines, string $organizationId): void
    {
        $held = $this->saleSourceService->heldByReadyFulfillments($sale, $organizationId)['by_source'];
        $saleLines = $this->saleSourceService->linesWithSources($sale, $organizationId)->whereIn('id', $lines->pluck('sale_line_id'));
        $items = $this->catalogInterface->trackedInventoryItems($organizationId, $saleLines->pluck('catalog_item_id'));
        $locations = $this->saleSourceService->inventoryLocations($saleLines->flatMap(fn (SaleLine $line): Collection => $line->sources->pluck('stock_location_id')), $organizationId);
        $freed = [];
        $movements = [];

        foreach ($saleLines as $line) {
            $warehouses = $lines->where('sale_line_id', $line->id)->pluck('stock_location_id');
            $owed = $line->quantity - $line->delivered_quantity;
            $surplus = $line->sources->sum(fn (SaleLineSource $source): int => $source->quantity - $source->delivered_quantity) - $owed;

            foreach ($line->sources->sortByDesc(fn (SaleLineSource $source): array => [$warehouses->contains($source->stock_location_id), $this->freeOf($source, $held)]) as $source) {
                $quantity = min($surplus, $this->freeOf($source, $held));
                if ($quantity <= 0) {
                    continue;
                }

                $surplus -= $quantity;
                $freed[] = ['sale_line_id' => $line->id, 'stock_location_id' => $source->stock_location_id, 'delivered' => 0, 'source_quantity' => $quantity];
                $movements[] = [
                    'item_id'     => $items->get($line->catalog_item_id),
                    'location_id' => $locations->get($source->stock_location_id),
                    'quantity'    => (string) $quantity,
                    'unit_code'   => $this->masterInterface->baseUnit($this->masterInterface->unit($line->display_unit_code)->group_id)->code,
                    ...($source->stock_ids === null ? [] : ['strategy' => DeductionStrategy::Manual->value, 'stock_ids' => $source->stock_ids]),
                ];
            }
        }

        if ($movements === []) {
            return;
        }

        $this->record($sale, $return, TransactionType::Release, 'cancel:release_surplus', $movements);
        $this->deliveryCounterService->uncount($sale, $freed, $organizationId);
    }

    /**
     * Freeing lots a ready fulfillment or another line counts on would leave it without its goods.
     *
     * @param  Collection<int, array{sale_line_id: string, stock_location_id: string, stock_id: string, delivered: int, source_quantity: int}>  $freed
     *
     * @throws SaleException If one of them names a lot to free, or holds more in its warehouse than would be left.
     */
    private function assertHeldByNothingElse(Sale $sale, SaleReturn $return, Collection $freed, string $organizationId): void
    {
        $held = $this->saleSourceService->heldByReadyFulfillments($sale, $organizationId);
        $saleLines = $this->saleSourceService->linesWithSources($sale, $organizationId);
        $sources = $saleLines->flatMap(fn (SaleLine $line): Collection => $line->sources);

        $stuck = $freed
            ->groupBy(fn (array $row): string => "{$row['sale_line_id']}:{$row['stock_location_id']}")
            ->filter(function (Collection $rows) use ($sources, $held): bool {
                ['sale_line_id' => $lineId, 'stock_location_id' => $warehouseId] = $rows->first();
                $source = $sources->where('sale_line_id', $lineId)->firstWhere('stock_location_id', $warehouseId);
                $named = $sources->where('sale_line_id', '!=', $lineId)->flatMap(fn (SaleLineSource $source): array => $source->stock_ids ?? [])->merge($held['stock_ids']);

                return $source === null
                    || $rows->sum('source_quantity') > $this->freeOf($source, $held['by_source'])
                    || $rows->pluck('stock_id')->intersect($named)->isNotEmpty();
            })
            ->flatten(1)
            ->pluck('sale_line_id');

        if ($stuck->isNotEmpty()) {
            throw SaleException::returnDeliveredAgain($return->number, $this->labels($saleLines->whereIn('id', $stuck)));
        }
    }

    /**
     * Blocks or frees, for the sale, the lots the movements brought in and no other.
     *
     * @param  Collection<int, InventoryMovement>  $entered
     * @param  Collection<string, int>  $quantities  in the base unit, keyed by stock id
     */
    private function moveLots(Sale $sale, SaleReturn $return, TransactionType $type, string $key, Collection $entered, Collection $quantities): void
    {
        $this->record($sale, $return, $type, $key, $entered->toBase()->map(fn (InventoryMovement $movement): array => [
            'item_id'     => $movement->item_id,
            'location_id' => $movement->location_id,
            'quantity'    => (string) $quantities->get($movement->stock_id),
            'unit_code'   => $movement->base_unit_code,
            'strategy'    => DeductionStrategy::Manual->value,
            'stock_ids'   => [$movement->stock_id],
            'metadata'    => $movement->metadata,
        ])->values()->all());
    }

    /**
     * Quantities are in the base unit: what is held of a lot may not be whole in the unit sold in.
     *
     * @param  list<array<string, mixed>>  $movements
     */
    private function record(Sale $sale, SaleReturn $return, TransactionType $type, string $key, array $movements): void
    {
        $this->inventoryInterface->recordTransaction([
            'idempotency_key'  => "sale_return:{$return->id}:{$key}",
            'reference_type'   => $sale->getMorphClass(),
            'reference_id'     => $sale->id,
            'transaction_type' => $type,
            'metadata'         => ['sale_return_id' => $return->id],
            'movements'        => $movements,
        ], []);
    }

    /**
     * The source of the warehouse a return line brought its goods to.
     *
     * @param  Collection<int, SaleReturnLine>  $lines
     * @return array{sale_line_id: string, stock_location_id: string}
     */
    private function sourceOf(InventoryMovement $movement, Collection $lines): array
    {
        $line = $lines->firstWhere('id', $movement->metadata['sale_return_line_id']);

        return ['sale_line_id' => $line->sale_line_id, 'stock_location_id' => (string) $line->stock_location_id];
    }

    /** @param array<string, int> $held by ready fulfillments, keyed by "{line id}:{stock location id}" */
    private function freeOf(SaleLineSource $source, array $held): int
    {
        return $source->quantity - $source->delivered_quantity - ($held["{$source->sale_line_id}:{$source->stock_location_id}"] ?? 0);
    }

    /**
     * @param  Collection<int, SaleLine>  $lines
     * @return list<string>
     */
    private function labels(Collection $lines): array
    {
        return $lines->map(fn (SaleLine $line): string => SaleSourceService::label($line->item_sku, $line->display_unit_code))->values()->all();
    }
}
