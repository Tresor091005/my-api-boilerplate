<?php

declare(strict_types=1);

namespace Lahatre\Sale\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Lahatre\Catalog\Contracts\CatalogInterface;
use Lahatre\Inventory\Contracts\InventoryInterface;
use Lahatre\Inventory\Enums\MovementType;
use Lahatre\Inventory\Enums\TransactionType;
use Lahatre\Inventory\Models\InventoryMovement;
use Lahatre\Inventory\Models\InventoryTransaction;
use Lahatre\Master\Contracts\MasterInterface;
use Lahatre\Sale\Data\ReturnOrigin;
use Lahatre\Sale\Data\SaleReturnData;
use Lahatre\Sale\Data\SaleReturnLineData;
use Lahatre\Sale\Enums\FulfillmentStatus;
use Lahatre\Sale\Enums\SaleReturnStatus;
use Lahatre\Sale\Enums\SaleStatus;
use Lahatre\Sale\Exceptions\SaleException;
use Lahatre\Sale\Models\FulfillmentLine;
use Lahatre\Sale\Models\FulfillmentLineLoss;
use Lahatre\Sale\Models\Sale;
use Lahatre\Sale\Models\SaleLine;
use Lahatre\Sale\Models\SaleReturn;
use Lahatre\Sale\Models\SaleReturnLine;
use Lahatre\Sale\Models\SaleReturnLineOrigin;
use Lahatre\Sale\Services\Concerns\LocksSale;
use Lahatre\Shared\Services\BusinessNumberService;
use Lahatre\Shared\Support\ProportionalSplit;

/**
 * Takes back goods of a sale that were delivered right: the sale owes them again, and they enter the
 * stock at the cost they left at.
 *
 * @phpstan-import-type DeliveredLot from DeliveredGoods
 */
final readonly class SaleReturnService
{
    use LocksSale;

    public function __construct(
        private SaleSourceService $saleSourceService,
        private DeliveryCounterService $deliveryCounterService,
        private HeldReturnService $heldReturnService,
        private CatalogInterface $catalogInterface,
        private InventoryInterface $inventoryInterface,
        private MasterInterface $masterInterface,
    ) {}

    /** @return Collection<int, SaleReturn> */
    public function list(Sale $sale): Collection
    {
        return SaleReturn::query()
            ->where('organization_id', currentOrganizationId())
            ->where('sale_id', $sale->id)
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();
    }

    /**
     * Writes a draft return of an active sale; nothing moves and nothing is held.
     *
     * @throws SaleException If the sale is not active, its mode takes no return, or a line is refused.
     */
    public function create(Sale $sale, SaleReturnData $data): SaleReturn
    {
        return $this->withLockedSale($sale, function (Sale $sale, string $organizationId) use ($data): SaleReturn {
            $this->assertTakesReturns($sale);
            $lines = $this->draftLines($sale, $data, $organizationId);

            $return = SaleReturn::query()->create([
                'organization_id' => $organizationId,
                'sale_id'         => $sale->id,
                'number'          => BusinessNumberService::next('sale_return'),
                'status'          => SaleReturnStatus::Draft,
                'reason'          => $data->reason,
                'created_by'      => $this->currentMemberRoleId(),
            ]);
            $this->insertLines($return, $lines);

            return $return;
        });
    }

    /**
     * Replaces the reason and the lines of a draft return whole.
     *
     * @throws SaleException If the sale is not active, the return is not a draft, or a line is refused.
     */
    public function replace(Sale $sale, SaleReturn $return, SaleReturnData $data): SaleReturn
    {
        return $this->withLockedSale($sale, function (Sale $sale, string $organizationId) use ($return, $data): SaleReturn {
            $this->assertTakesReturns($sale);
            $return = $this->lockedReturn($sale, $return, SaleReturnStatus::Draft, $organizationId);
            $lines = $this->draftLines($sale, $data, $organizationId);

            SaleReturnLine::query()
                ->where('organization_id', $organizationId)
                ->where('return_id', $return->id)
                ->delete();
            $this->insertLines($return, $lines);
            $return->reason = $data->reason;
            $return->touch();

            return $return;
        });
    }

    /** @throws SaleException If the return is not a draft. */
    public function delete(Sale $sale, SaleReturn $return): void
    {
        $this->withLockedSale($sale, function (Sale $sale, string $organizationId) use ($return): void {
            $this->lockedReturn($sale, $return, SaleReturnStatus::Draft, $organizationId)->delete();
        });
    }

    /**
     * The goods are back: they enter the stock at the cost they left at, in the warehouse each line
     * names, and the sale owes them again, blocked for it when it keeps what it owes blocked.
     *
     * @throws SaleException If the sale is not active, the return is not a draft, more comes back than the customer still has, or a warehouse is missing, closed or one too many for its line.
     */
    public function complete(Sale $sale, SaleReturn $return): SaleReturn
    {
        return $this->withLockedSale($sale, function (Sale $sale, string $organizationId) use ($return): SaleReturn {
            $this->assertTakesReturns($sale);
            $return = $this->lockedReturn($sale, $return, SaleReturnStatus::Draft, $organizationId);
            $saleLines = $this->saleLines($sale, $organizationId);
            $lines = $this->returnLines($return, $organizationId);
            $origins = $this->origins($sale, $lines, $saleLines, $organizationId);

            $in = $this->bringIn($return, $this->enteringStock($sale, $origins, $saleLines, $organizationId), $organizationId);
            $return->in_transaction_id = $in?->id;
            $this->keepOrigins($return, $origins, $organizationId);
            if ($in !== null && $sale->mode->flow()->holdsGoods()) {
                $this->heldReturnService->hold($sale, $return, $lines, $in, $organizationId);
            }
            $this->deliveryCounterService->uncount($sale, $origins->map(fn (ReturnOrigin $origin): array => [
                'sale_line_id'      => $origin->line->sale_line_id,
                'stock_location_id' => $origin->fulfillmentLine->stock_location_id,
                'delivered'         => $origin->quantity,
                'source_quantity'   => $origin->quantity,
            ])->all(), $organizationId);

            $return->status = SaleReturnStatus::Completed;
            $return->completed_at = now();
            $return->completed_by = $this->currentMemberRoleId();
            $return->save();

            return $return;
        });
    }

    /**
     * Erases a completed return recorded by mistake: its goods leave the stock again and the sale
     * counts them as delivered, as before.
     *
     * @throws SaleException If the sale is not active, the return is not completed, its goods were delivered again, left the stock or are held for something else, or a warehouse they entered is closed.
     */
    public function cancel(Sale $sale, SaleReturn $return, string $reason): SaleReturn
    {
        return $this->withLockedSale($sale, function (Sale $sale, string $organizationId) use ($return, $reason): SaleReturn {
            $this->assertTakesReturns($sale);
            $return = $this->lockedReturn($sale, $return, SaleReturnStatus::Completed, $organizationId);
            $lines = $this->returnLines($return, $organizationId);
            $entered = $this->inventoryInterface->movementsOf(array_filter([$return->in_transaction_id]));
            $blocked = $this->inventoryInterface->blockedQuantities($sale->getMorphClass(), $sale->id, $entered->pluck('stock_id')->all());
            $this->assertStillOwed($sale, $return, $lines, $organizationId);
            $this->assertStillThere($return, $lines, $entered, $blocked, $organizationId);

            $rows = SaleReturnLineOrigin::query()
                ->where('organization_id', $organizationId)
                ->whereIn('return_line_id', $lines->pluck('id'))
                ->with('fulfillmentLine')
                ->get()
                ->map(fn (SaleReturnLineOrigin $origin): array => [
                    'sale_line_id'      => (string) $origin->fulfillmentLine?->sale_line_id,
                    'stock_location_id' => $origin->fulfillmentLine?->stock_location_id,
                    'quantity'          => $origin->quantity,
                ]);
            $this->deliveryCounterService->count($sale, $rows->all(), raisesSources: true, organizationId: $organizationId);
            if ($sale->mode->flow()->holdsGoods()) {
                $this->heldReturnService->releaseLots($sale, $return, $lines, $entered, $blocked, $organizationId);
                $this->heldReturnService->releaseSurplus($sale, $return, $lines, $organizationId);
            }
            if ($return->in_transaction_id !== null) {
                $this->inventoryInterface->reverseTransaction($return->in_transaction_id, ['sale_return_id' => $return->id], []);
            }

            $return->status = SaleReturnStatus::Cancelled;
            $return->cancelled_at = now();
            $return->cancelled_by = $this->currentMemberRoleId();
            $return->cancellation_reason = $reason;
            $return->save();

            return $return;
        });
    }

    /**
     * The lines of a draft, checked as completion will check them again.
     *
     * @throws SaleException If a warehouse is missing, unavailable, one too many for its line or given for an item that tracks no stock, or more comes back than the customer still has.
     *
     * @return Collection<int, SaleReturnLine> not saved
     */
    private function draftLines(Sale $sale, SaleReturnData $data, string $organizationId): Collection
    {
        $saleLines = $this->saleLines($sale, $organizationId);
        $lines = $data->lines->map(fn (SaleReturnLineData $line): SaleReturnLine => new SaleReturnLine([
            'organization_id'   => $organizationId,
            'sale_line_id'      => $line->saleLineId,
            'stock_location_id' => $line->stockLocationId,
            'fulfillment_id'    => $line->fulfillmentId,
            'stock_id'          => $line->stockId,
            'quantity'          => $this->saleSourceService->baseQuantity($saleLines->get($line->saleLineId), $line->quantity),
        ]));

        $located = $lines->whereNotNull('stock_location_id');
        $this->saleSourceService->assertWarehousesActive($located->pluck('stock_location_id')->values(), $organizationId);
        $tracked = $this->catalogInterface->trackedInventoryItems($organizationId, $saleLines->pluck('catalog_item_id'));
        $untracked = $located->reject(fn (SaleReturnLine $line): bool => $tracked->has($saleLines->get($line->sale_line_id)->catalog_item_id));
        if ($untracked->isNotEmpty()) {
            throw SaleException::sourcesOnUntrackedItems($this->labels($untracked, $saleLines));
        }

        $this->enteringStock($sale, $this->origins($sale, $lines, $saleLines, $organizationId), $saleLines, $organizationId);

        return $lines;
    }

    /**
     * Finds the delivery and the lots each line comes from. A line that names a lot, then one that
     * names a delivery, goes first: it can take nothing else.
     *
     * @param  Collection<int, SaleReturnLine>  $lines
     * @param  Collection<string, SaleLine>  $saleLines
     *
     * @throws SaleException If more comes back than the customer still has.
     *
     * @return Collection<int, ReturnOrigin>
     */
    private function origins(Sale $sale, Collection $lines, Collection $saleLines, string $organizationId): Collection
    {
        $goods = $this->deliveredGoods($sale, $lines->pluck('sale_line_id')->unique(), $organizationId);
        $origins = collect();
        $exceeding = collect();

        foreach ($lines->sortBy(fn (SaleReturnLine $line): int => match (true) {
            $line->stock_id !== null       => 0,
            $line->fulfillment_id !== null => 1,
            default                        => 2,
        }) as $line) {
            $taken = $goods->take($line);
            $taken === null ? $exceeding->push($line) : $origins->push(...$taken);
        }

        if ($exceeding->isNotEmpty()) {
            throw SaleException::returnExceedsDelivered($this->labels($exceeding, $saleLines));
        }

        return $origins;
    }

    /**
     * What completed fulfillments delivered of these lines, less what was lost on the way and what
     * completed returns already took back.
     *
     * @param  Collection<int, string>  $saleLineIds
     */
    private function deliveredGoods(Sale $sale, Collection $saleLineIds, string $organizationId): DeliveredGoods
    {
        $fulfillmentLines = FulfillmentLine::query()
            ->join('sale_fulfillments', function ($join) use ($organizationId): void {
                $join->on('sale_fulfillments.id', '=', 'sale_fulfillment_lines.fulfillment_id')
                    ->where('sale_fulfillments.organization_id', $organizationId);
            })
            ->where('sale_fulfillment_lines.organization_id', $organizationId)
            ->whereIn('sale_fulfillment_lines.sale_line_id', $saleLineIds)
            ->where('sale_fulfillments.sale_id', $sale->id)
            ->where('sale_fulfillments.status', FulfillmentStatus::Completed)
            ->orderByDesc('sale_fulfillments.completed_at')
            ->orderByDesc('sale_fulfillments.id')
            ->orderByDesc('sale_fulfillment_lines.id')
            ->get(['sale_fulfillment_lines.*', 'sale_fulfillments.out_transaction_id']);

        $movements = $this->inventoryInterface->movementsOf($fulfillmentLines->pluck('out_transaction_id')->filter()->unique()->values()->all())
            ->groupBy(fn (InventoryMovement $movement): string => (string) $movement->metadata['sale_fulfillment_line_id']);
        $lost = FulfillmentLineLoss::query()
            ->where('organization_id', $organizationId)
            ->whereIn('fulfillment_line_id', $fulfillmentLines->pluck('id'))
            ->pluck('quantity', 'out_movement_id');
        $returned = SaleReturnLineOrigin::query()
            ->where('organization_id', $organizationId)
            ->whereIn('fulfillment_line_id', $fulfillmentLines->pluck('id'))
            ->whereExists(fn ($query) => $query->from('sale_return_lines')
                ->join('sale_returns', 'sale_returns.id', '=', 'sale_return_lines.return_id')
                ->where('sale_return_lines.organization_id', $organizationId)
                ->where('sale_returns.organization_id', $organizationId)
                ->whereColumn('sale_return_lines.id', 'sale_return_line_origins.return_line_id')
                ->where('sale_returns.status', SaleReturnStatus::Completed->value))
            ->get()
            ->groupBy(fn (SaleReturnLineOrigin $origin): string => $origin->out_movement_id ?? $origin->fulfillment_line_id);

        $lots = [];
        foreach ($fulfillmentLines as $line) {
            foreach ($movements->get($line->id, collect())->sortByDesc('id') as $movement) {
                $lots[] = $this->leftOf($line, $movement, $movement->quantity, $lost->get($movement->id, 0), $returned->get($movement->id, collect()));
            }
            if (!$movements->has($line->id)) {
                $lots[] = $this->leftOf($line, null, $line->quantity, $line->lost_quantity, $returned->get($line->id, collect()));
            }
        }

        return new DeliveredGoods($lots);
    }

    /**
     * @param  Collection<int, SaleReturnLineOrigin>  $returned
     * @return DeliveredLot
     */
    private function leftOf(FulfillmentLine $line, ?InventoryMovement $movement, int $delivered, int $lost, Collection $returned): array
    {
        $quantity = $delivered - $lost;
        $parts = (array) $movement?->cost_breakdown;
        if ($lost > 0 && $quantity > 0) {
            $parts = ProportionalSplit::pieces($parts, held: $delivered, taken: $lost, taking: $quantity);
        }

        foreach ($returned as $origin) {
            $quantity -= $origin->quantity;
            $parts = ProportionalSplit::without($parts, (array) $origin->cost_breakdown);
        }

        return ['fulfillment_line' => $line, 'movement' => $movement, 'quantity' => $quantity, 'parts' => $parts];
    }

    /**
     * The origins that go back into the stock: goods that left it, of items it still follows.
     *
     * @param  Collection<int, ReturnOrigin>  $origins
     * @param  Collection<string, SaleLine>  $saleLines
     *
     * @throws SaleException If a line does not say which warehouse its goods come back to, or names one too many for its sale line.
     *
     * @return Collection<int, ReturnOrigin>
     */
    private function enteringStock(Sale $sale, Collection $origins, Collection $saleLines, string $organizationId): Collection
    {
        $tracked = $this->catalogInterface->trackedInventoryItems($organizationId, $saleLines->pluck('catalog_item_id'));
        $entering = $origins->filter(fn (ReturnOrigin $origin): bool => $origin->movement !== null
            && $tracked->has($saleLines->get($origin->line->sale_line_id)->catalog_item_id));

        $missing = $entering->pluck('line')->whereNull('stock_location_id');
        if ($missing->isNotEmpty()) {
            throw SaleException::returnWarehousesMissing($this->labels($missing, $saleLines));
        }
        if ($sale->mode->flow()->holdsGoods()) {
            $this->heldReturnService->assertSourcesFit($sale, $entering->pluck('line'), $organizationId);
        }

        return $entering->values();
    }

    /**
     * Brings the goods in, each origin as a lot of its own: its cost, and the date and metadata of
     * the lot it left.
     *
     * @param  Collection<int, ReturnOrigin>  $entering
     *
     * @throws SaleException If a warehouse is unavailable.
     *
     * @return InventoryTransaction|null with its movements, null when nothing enters the stock
     */
    private function bringIn(SaleReturn $return, Collection $entering, string $organizationId): ?InventoryTransaction
    {
        if ($entering->isEmpty()) {
            return null;
        }

        $warehouseIds = $entering->map(fn (ReturnOrigin $origin): string => (string) $origin->line->stock_location_id);
        // the request names no line inventory's field errors could point at
        $this->saleSourceService->assertWarehousesActive($warehouseIds, $organizationId);
        $locations = $this->saleSourceService->inventoryLocations($warehouseIds, $organizationId);

        return $this->inventoryInterface->recordTransaction([
            'idempotency_key'  => "sale_return:{$return->id}:complete",
            'reference_type'   => $return->getMorphClass(),
            'reference_id'     => $return->id,
            'transaction_type' => TransactionType::In,
            'metadata'         => ['sale_return_id' => $return->id],
            'movements'        => $entering->map(function (ReturnOrigin $origin) use ($locations): array {
                $movement = $origin->movement;

                return [
                    'item_id'        => $movement->item_id,
                    'location_id'    => $locations->get((string) $origin->line->stock_location_id),
                    'type'           => MovementType::In,
                    'quantity'       => (string) $origin->quantity,
                    'unit_code'      => $movement->base_unit_code,
                    'total_cost'     => $this->masterInterface->fromMinor((string) $origin->totalCost(), $movement->currency_code),
                    'currency_code'  => $movement->currency_code,
                    'cost_breakdown' => $origin->costBreakdown,
                    'metadata'       => ['sale_return_line_id' => $origin->line->id],
                    'stock_metadata' => $movement->stock_metadata_snapshot,
                    ...$this->expiration($movement),
                ];
            })->all(),
        ]);
    }

    /**
     * The date is the lot's, which may have been corrected since the goods left; the item may have
     * started or stopped expiring since.
     *
     * @return array{}|array{expiration_date: string}|array{expiration_unknown: true}
     */
    private function expiration(InventoryMovement $movement): array
    {
        $date = $movement->stock->expiration_date;

        return match (true) {
            !$movement->item->is_expirable => [],
            $date === null                 => ['expiration_unknown' => true],
            default                        => ['expiration_date' => $date->toDateString()],
        };
    }

    /** @param Collection<int, ReturnOrigin> $origins */
    private function keepOrigins(SaleReturn $return, Collection $origins, string $organizationId): void
    {
        $now = now();
        SaleReturnLineOrigin::query()->insert($origins->map(fn (ReturnOrigin $origin): array => [
            'id'                  => (string) Str::uuid7(),
            'organization_id'     => $organizationId,
            'return_line_id'      => $origin->line->id,
            'fulfillment_line_id' => $origin->fulfillmentLine->id,
            'out_movement_id'     => $origin->movement?->id,
            'quantity'            => $origin->quantity,
            'total_cost'          => $origin->totalCost(),
            'cost_breakdown'      => $origin->movement === null ? null : json_encode($origin->costBreakdown, JSON_THROW_ON_ERROR),
            'created_at'          => $now,
            'updated_at'          => $now,
        ])->all());

        DB::update(
            'UPDATE sale_return_lines SET total_cost = (SELECT SUM(origins.total_cost) FROM sale_return_line_origins AS origins WHERE origins.organization_id = sale_return_lines.organization_id AND origins.return_line_id = sale_return_lines.id), updated_at = ? WHERE organization_id = ? AND return_id = ?',
            [$now, $organizationId, $return->id],
        );
    }

    /**
     * A cancelled return counts its goods as delivered again, which they may be already.
     *
     * @param  Collection<int, SaleReturnLine>  $lines
     *
     * @throws SaleException If a line would then deliver more than it sold, its ready fulfillments included.
     */
    private function assertStillOwed(Sale $sale, SaleReturn $return, Collection $lines, string $organizationId): void
    {
        $saleLines = $this->saleLines($sale, $organizationId);
        $held = $this->saleSourceService->heldByReadyFulfillments($sale, $organizationId)['by_line'];
        $exceeding = $lines->groupBy('sale_line_id')->filter(function (Collection $lines, string $id) use ($saleLines, $held): bool {
            $saleLine = $saleLines->get($id);

            return $saleLine->delivered_quantity + ($held[$id] ?? 0) + $lines->sum('quantity') > $saleLine->quantity;
        });

        if ($exceeding->isNotEmpty()) {
            throw SaleException::returnDeliveredAgain($return->number, $this->labels($exceeding->flatten(1), $saleLines));
        }
    }

    /**
     * The goods a cancelled return takes out again must be where they entered, free or held by the sale.
     *
     * @param  Collection<int, SaleReturnLine>  $lines
     * @param  Collection<int, InventoryMovement>  $entered  what the return brought in
     * @param  Collection<string, int>  $blocked  what the sale holds of these lots, keyed by stock id
     *
     * @throws SaleException If a warehouse they entered is closed, or some left it or were blocked for something else since.
     */
    private function assertStillThere(SaleReturn $return, Collection $lines, Collection $entered, Collection $blocked, string $organizationId): void
    {
        $enteredLines = $lines->whereIn('id', $entered->map(fn (InventoryMovement $movement): string => (string) $movement->metadata['sale_return_line_id']));
        $this->saleSourceService->assertWarehousesActive($enteredLines->map(fn (SaleReturnLine $line): string => (string) $line->stock_location_id), $organizationId);

        if ($entered->contains(fn (InventoryMovement $movement): bool => $movement->stock->remaining + $blocked->get($movement->stock_id, 0) < $movement->quantity)) {
            throw SaleException::returnGoodsUsed($return->number);
        }
    }

    /** @throws SaleException If the sale is not active or its mode takes no return. */
    private function assertTakesReturns(Sale $sale): void
    {
        if (!$sale->mode->flow()->takesFulfillments()) {
            throw SaleException::returnsNotTaken($sale->number, $sale->mode->value);
        }
        if ($sale->status !== SaleStatus::Active) {
            throw SaleException::saleNotActive($sale->number, $sale->status->value);
        }
    }

    /** @throws SaleException If the return is not in the status the gesture needs. */
    private function lockedReturn(Sale $sale, SaleReturn $return, SaleReturnStatus $expected, string $organizationId): SaleReturn
    {
        /** @var SaleReturn $locked */
        $locked = SaleReturn::query()
            ->where('organization_id', $organizationId)
            ->where('sale_id', $sale->id)
            ->whereKey($return->id)
            ->lockForUpdate()
            ->firstOrFail();

        if ($locked->status !== $expected) {
            throw SaleException::returnNotInStatus($locked->number, $locked->status->value, $expected->value);
        }

        return $locked;
    }

    /** @param Collection<int, SaleReturnLine> $lines */
    private function insertLines(SaleReturn $return, Collection $lines): void
    {
        $now = now();
        SaleReturnLine::query()->insert($lines->map(fn (SaleReturnLine $line): array => [
            'id'        => (string) Str::uuid7(),
            'return_id' => $return->id,
            ...$line->getAttributes(),
            'created_at' => $now,
            'updated_at' => $now,
        ])->all());
    }

    /** @return Collection<string, SaleLine> keyed by id */
    private function saleLines(Sale $sale, string $organizationId): Collection
    {
        return SaleLine::query()
            ->where('organization_id', $organizationId)
            ->where('sale_id', $sale->id)
            ->get()
            ->keyBy('id');
    }

    /** @return Collection<int, SaleReturnLine> */
    private function returnLines(SaleReturn $return, string $organizationId): Collection
    {
        return SaleReturnLine::query()
            ->where('organization_id', $organizationId)
            ->where('return_id', $return->id)
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();
    }

    /**
     * @param  Collection<int, SaleReturnLine>  $lines
     * @param  Collection<string, SaleLine>  $saleLines
     * @return list<string>
     */
    private function labels(Collection $lines, Collection $saleLines): array
    {
        return $lines->map(fn (SaleReturnLine $line): string => SaleSourceService::label(
            $saleLines->get($line->sale_line_id)->item_sku,
            $saleLines->get($line->sale_line_id)->display_unit_code,
        ))->unique()->values()->all();
    }
}
