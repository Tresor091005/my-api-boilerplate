<?php

declare(strict_types=1);

namespace Lahatre\Sale\Services;

use Illuminate\Database\Eloquent\Model;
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
use Lahatre\Inventory\Models\InventoryTransaction;
use Lahatre\Inventory\Services\CostBreakdown;
use Lahatre\Master\Contracts\MasterInterface;
use Lahatre\Sale\Data\FulfillmentCompletionData;
use Lahatre\Sale\Data\FulfillmentData;
use Lahatre\Sale\Data\FulfillmentLineData;
use Lahatre\Sale\Data\FulfillmentLossData;
use Lahatre\Sale\Enums\FulfillmentStatus;
use Lahatre\Sale\Enums\SaleReturnStatus;
use Lahatre\Sale\Enums\SaleStatus;
use Lahatre\Sale\Exceptions\SaleException;
use Lahatre\Sale\Models\Fulfillment;
use Lahatre\Sale\Models\FulfillmentLine;
use Lahatre\Sale\Models\FulfillmentLineLoss;
use Lahatre\Sale\Models\Sale;
use Lahatre\Sale\Models\SaleLine;
use Lahatre\Sale\Models\SaleLineSource;
use Lahatre\Sale\Models\SaleReturn;
use Lahatre\Sale\Services\Concerns\LocksSale;
use Lahatre\Sale\Services\Fulfillment\FulfillmentFlow;
use Lahatre\Shared\Services\BusinessNumberService;
use Lahatre\Shared\Support\ProportionalSplit;

/**
 * Hands the goods of a sale over, whatever its mode: the mode's flow says what moves in the stock
 * at each gesture. Every gesture locks the sale, so the counters of its lines stay exact.
 *
 * @phpstan-type FulfillmentRow array{sale_line_id: string, stock_location_id: string|null, quantity: int, stock_ids: list<string>|null}
 */
final readonly class FulfillmentService
{
    use LocksSale;

    public function __construct(
        private SaleSourceService $saleSourceService,
        private DeliveryCounterService $deliveryCounterService,
        private CatalogInterface $catalogInterface,
        private InventoryInterface $inventoryInterface,
        private MasterInterface $masterInterface,
    ) {}

    /** @return Collection<int, Fulfillment> */
    public function list(Sale $sale): Collection
    {
        return Fulfillment::query()
            ->where('organization_id', currentOrganizationId())
            ->where('sale_id', $sale->id)
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();
    }

    /**
     * Prepares a draft fulfillment of an active sale; nothing moves.
     *
     * @throws SaleException If the sale is not active, its mode hands everything over at confirmation, or a line is refused.
     */
    public function create(Sale $sale, FulfillmentData $data): Fulfillment
    {
        return $this->withLockedSale($sale, function (Sale $sale, string $organizationId) use ($data): Fulfillment {
            $flow = $this->flowTakingFulfillments($sale);
            $lines = $this->saleSourceService->linesWithSources($sale, $organizationId)->keyBy('id');
            $rows = $this->rows($lines, $data);
            $this->assertRows($sale, $flow, $lines, $rows, null, $organizationId);

            $fulfillment = Fulfillment::query()->create([
                'organization_id' => $organizationId,
                'sale_id'         => $sale->id,
                'number'          => BusinessNumberService::next('sale_fulfillment'),
                'status'          => FulfillmentStatus::Draft,
                'created_by'      => $this->currentMemberRoleId(),
            ]);
            $this->insertLines($fulfillment, $rows);

            return $fulfillment;
        });
    }

    /**
     * Replaces the lines of a draft fulfillment whole.
     *
     * @throws SaleException If the sale is not active, the fulfillment is not a draft, or a line is refused.
     */
    public function replace(Sale $sale, Fulfillment $fulfillment, FulfillmentData $data): Fulfillment
    {
        return $this->withLockedSale($sale, function (Sale $sale, string $organizationId) use ($fulfillment, $data): Fulfillment {
            $flow = $this->flowTakingFulfillments($sale);
            $fulfillment = $this->lockedFulfillment($sale, $fulfillment, FulfillmentStatus::Draft, $organizationId);
            $lines = $this->saleSourceService->linesWithSources($sale, $organizationId)->keyBy('id');
            $rows = $this->rows($lines, $data);
            $this->assertRows($sale, $flow, $lines, $rows, $fulfillment->id, $organizationId);

            FulfillmentLine::query()
                ->where('organization_id', $organizationId)
                ->where('fulfillment_id', $fulfillment->id)
                ->delete();
            $this->insertLines($fulfillment, $rows);
            $fulfillment->touch();

            return $fulfillment;
        });
    }

    /** @throws SaleException If the fulfillment is not a draft. */
    public function delete(Sale $sale, Fulfillment $fulfillment): void
    {
        $this->withLockedSale($sale, function (Sale $sale, string $organizationId) use ($fulfillment): void {
            $this->lockedFulfillment($sale, $fulfillment, FulfillmentStatus::Draft, $organizationId)->delete();
        });
    }

    /**
     * The goods are picked: checked again, then blocked for the fulfillment when the mode has not
     * blocked them for the sale already; the lots it names must then be held by the sale, and named
     * by no other ready fulfillment. A shortage refuses and nothing moves.
     *
     * @throws SaleException If the sale is not active, the fulfillment is not a draft, a line is refused, or the stock is short.
     */
    public function ready(Sale $sale, Fulfillment $fulfillment): Fulfillment
    {
        return $this->withLockedSale($sale, function (Sale $sale, string $organizationId) use ($fulfillment): Fulfillment {
            $flow = $this->flowTakingFulfillments($sale);
            $fulfillment = $this->lockedFulfillment($sale, $fulfillment, FulfillmentStatus::Draft, $organizationId);
            $lines = $this->saleSourceService->linesWithSources($sale, $organizationId)->keyBy('id');
            $fulfillmentLines = $this->fulfillmentLines($fulfillment, $organizationId);
            $tracked = $this->assertRows($sale, $flow, $lines, $fulfillmentLines->map(fn (FulfillmentLine $line): array => [
                'sale_line_id'      => $line->sale_line_id,
                'stock_location_id' => $line->stock_location_id,
                'quantity'          => $line->quantity,
                'stock_ids'         => $line->stock_ids,
            ])->all(), $fulfillment->id, $organizationId);

            $reference = $flow->blockReference($sale, $fulfillment);
            if ($reference !== null) {
                $transaction = $this->transaction($sale, $fulfillment, $lines, $fulfillmentLines, $tracked, TransactionType::Block, $reference, "sale_fulfillment:{$fulfillment->id}:ready:".Str::uuid7(), $organizationId);
                $fulfillment->block_transaction_id = $this->record($sale, $transaction)?->id;
            } else {
                $this->assertStillHeld($sale, $this->transaction($sale, $fulfillment, $lines, $fulfillmentLines, $tracked, TransactionType::Release, $sale, "sale_fulfillment:{$fulfillment->id}:ready:preview", $organizationId));
            }

            $fulfillment->status = FulfillmentStatus::Ready;
            $fulfillment->ready_at = now();
            $fulfillment->ready_by = $this->currentMemberRoleId();
            $fulfillment->save();

            return $fulfillment;
        });
    }

    /**
     * Whether the sale holds what a fulfillment hands over, tried on the stock without moving any.
     *
     * @param  array{payload: array<string, mixed>, error_key_map: array<string, string>, movements: list<array{line: SaleLine, stock_location_id: string}>}|null  $release
     *
     * @throws SaleException If the sale holds less, or other ready fulfillments name these lots.
     */
    private function assertStillHeld(Sale $sale, ?array $release): void
    {
        if ($release === null) {
            return;
        }

        try {
            $this->inventoryInterface->previewTransaction($release['payload'], $release['error_key_map']);
        } catch (InsufficientStockException $shortage) {
            throw $this->saleSourceService->stockShort($sale, $release, $shortage);
        }
    }

    /**
     * Takes a ready fulfillment back to draft, releasing what it blocked.
     *
     * @throws SaleException If the fulfillment is not ready.
     */
    public function unready(Sale $sale, Fulfillment $fulfillment): Fulfillment
    {
        return $this->withLockedSale($sale, function (Sale $sale, string $organizationId) use ($fulfillment): Fulfillment {
            $fulfillment = $this->lockedFulfillment($sale, $fulfillment, FulfillmentStatus::Ready, $organizationId);

            if ($fulfillment->block_transaction_id !== null) {
                $this->inventoryInterface->reverseTransaction($fulfillment->block_transaction_id, null, []);
            }

            $fulfillment->status = FulfillmentStatus::Draft;
            $fulfillment->block_transaction_id = null;
            $fulfillment->ready_at = null;
            $fulfillment->ready_by = null;
            $fulfillment->save();

            return $fulfillment;
        });
    }

    /**
     * Hands a ready fulfillment over: its blocked goods leave the stock, each line keeps its cost,
     * and the lines and sources of the sale count what they delivered. Goods lost on the way left
     * the stock too, but the sale owes them again: see `loseOnTheWay`. Never moves stock twice.
     *
     * @throws SaleException If the sale is not active, the fulfillment is not ready, more is lost than a line hands over or took from a lot named, or the goods blocked fall short.
     */
    public function complete(Sale $sale, Fulfillment $fulfillment, FulfillmentCompletionData $data): Fulfillment
    {
        return $this->withLockedSale($sale, function (Sale $sale, string $organizationId) use ($fulfillment, $data): Fulfillment {
            $flow = $this->flowTakingFulfillments($sale);
            $fulfillment = $this->lockedFulfillment($sale, $fulfillment, FulfillmentStatus::Ready, $organizationId);
            $lines = $this->saleSourceService->linesWithSources($sale, $organizationId)->keyBy('id');
            $lost = $this->lostOnTheWay($fulfillment, $lines, $data, $organizationId);

            $out = $this->takeOut($sale, $flow, $fulfillment, $lines, $flow->outReference($sale, $fulfillment), isFromBlocked: true, idempotencyKey: "sale_fulfillment:{$fulfillment->id}:complete", organizationId: $organizationId);
            if ($lost->isNotEmpty()) {
                $this->loseOnTheWay($sale, $flow, $fulfillment, $lines, $lost, $data, $out, $organizationId);
            }

            return $fulfillment;
        });
    }

    /**
     * Erases a completed fulfillment recorded by mistake: its goods come back to the stock at their
     * cost, blocked again for the sale when the sale held them, and the lines and sources of the sale
     * no longer count them. A mode that hands everything over at confirmation takes no such gesture;
     * a return records what comes back, and changes the mode.
     *
     * @throws SaleException If the sale is not active or takes no fulfillment, the fulfillment is not completed, some of its goods came back, or one of its warehouses is closed.
     */
    public function cancel(Sale $sale, Fulfillment $fulfillment, string $reason): Fulfillment
    {
        return $this->withLockedSale($sale, function (Sale $sale, string $organizationId) use ($fulfillment, $reason): Fulfillment {
            $flow = $this->flowTakingFulfillments($sale);
            $fulfillment = $this->lockedFulfillment($sale, $fulfillment, FulfillmentStatus::Completed, $organizationId);
            $fulfillmentLines = $this->fulfillmentLines($fulfillment, $organizationId);
            $this->assertNothingReturned($fulfillment, $fulfillmentLines, $organizationId);
            $lines = $this->saleSourceService->linesWithSources($sale, $organizationId)->keyBy('id');
            $tracked = $this->catalogInterface->trackedInventoryItems($organizationId, $lines->pluck('catalog_item_id'));

            if ($fulfillment->out_transaction_id !== null) {
                // the request names no line inventory's field errors could point at
                $this->saleSourceService->assertWarehousesActive($fulfillmentLines->pluck('stock_location_id')->filter()->values(), $organizationId);
                $reversal = $this->inventoryInterface->reverseTransaction($fulfillment->out_transaction_id, ['sale_fulfillment_id' => $fulfillment->id]);
                $this->nameNewLots($lines, $fulfillmentLines, $reversal, $organizationId);
                if ($flow->holdsGoods()) {
                    $this->holdFreeLots($sale, $fulfillment, $reversal);
                }
            }

            $reference = $flow->blockReference($sale, $fulfillment);
            $restored = $reference === null ? $this->restoredSources($lines, $fulfillmentLines) : collect();
            $release = $reference === null
                ? $fulfillmentLines->map(fn (FulfillmentLine $line): FulfillmentLine => (clone $line)->setAttribute('quantity', $line->lost_quantity - ($restored->get($line->id) ?? 0)))
                : $fulfillmentLines;
            $this->record($sale, $this->transaction($sale, $fulfillment, $lines, $release->filter(fn (FulfillmentLine $line): bool => $line->quantity > 0)->values(), $tracked, TransactionType::Release, $reference ?? $sale, "sale_fulfillment:{$fulfillment->id}:cancel:release", $organizationId, keepsLots: false));

            $this->saleSourceService->addToSources($fulfillmentLines->toBase()
                ->filter(fn (FulfillmentLine $line): bool => ($restored->get($line->id) ?? 0) > 0)
                ->map(fn (FulfillmentLine $line): array => [
                    'sale_line_id'      => $line->sale_line_id,
                    'stock_location_id' => (string) $line->stock_location_id,
                    'quantity'          => $restored->get($line->id),
                ]), $organizationId);
            $this->deliveryCounterService->uncount($sale, $fulfillmentLines->map(fn (FulfillmentLine $line): array => [
                'sale_line_id'      => $line->sale_line_id,
                'stock_location_id' => $line->stock_location_id,
                'delivered'         => $line->quantity - $line->lost_quantity,
                'source_quantity'   => $reference === null ? 0 : $line->quantity,
            ])->values()->all(), $organizationId);

            $fulfillment->status = FulfillmentStatus::Cancelled;
            $fulfillment->cancelled_at = now();
            $fulfillment->cancelled_by = $this->currentMemberRoleId();
            $fulfillment->cancellation_reason = $reason;
            $fulfillment->save();

            return $fulfillment;
        });
    }

    /**
     * Goods handed over at confirmation were never blocked, so they come back free. A return changed
     * the mode of the sale since: it now holds what it owes.
     */
    private function holdFreeLots(Sale $sale, Fulfillment $fulfillment, InventoryTransaction $reversal): void
    {
        $entered = $reversal->movements->where('movement_type', MovementType::In);
        $blocked = $this->inventoryInterface->blockedQuantities($sale->getMorphClass(), $sale->id, $entered->pluck('stock_id')->values()->all());
        $free = $entered->reject(fn (InventoryMovement $movement): bool => $blocked->has($movement->stock_id));

        if ($free->isNotEmpty()) {
            $this->saleSourceService->moveLots($sale, TransactionType::Block, "sale_fulfillment:{$fulfillment->id}:cancel:hold", $free, $free->pluck('quantity', 'stock_id'), ['sale_fulfillment_id' => $fulfillment->id]);
        }
    }

    /**
     * Goods that came back are in the stock already: erasing their delivery would bring them in twice.
     *
     * @param  Collection<int, FulfillmentLine>  $fulfillmentLines
     *
     * @throws SaleException If a completed return took goods of the fulfillment back.
     */
    private function assertNothingReturned(Fulfillment $fulfillment, Collection $fulfillmentLines, string $organizationId): void
    {
        $returnNumbers = SaleReturn::query()
            ->where('organization_id', $organizationId)
            ->where('sale_id', $fulfillment->sale_id)
            ->where('status', SaleReturnStatus::Completed)
            ->whereHas('lines.origins', fn ($query) => $query->whereIn('fulfillment_line_id', $fulfillmentLines->pluck('id')))
            ->orderBy('number')
            ->pluck('number');

        if ($returnNumbers->isNotEmpty()) {
            throw SaleException::fulfillmentReturned($fulfillment->number, $returnNumbers->all());
        }
    }

    /**
     * What a cancelled fulfillment gives back to the sources its losses took from: only what each
     * line still lacks, since the seller may have sourced it elsewhere since.
     *
     * @param  Collection<string, SaleLine>  $lines  with their sources
     * @param  \Illuminate\Database\Eloquent\Collection<int, FulfillmentLine>  $fulfillmentLines
     * @return Collection<string, int> keyed by fulfillment line id
     */
    private function restoredSources(Collection $lines, \Illuminate\Database\Eloquent\Collection $fulfillmentLines): Collection
    {
        $lacking = $lines->map(fn (SaleLine $line): int => max(0, $line->quantity - (int) $line->sources->sum('quantity')));
        $restored = collect();

        foreach ($fulfillmentLines as $line) {
            $taken = $line->lost_quantity - (int) $line->held_again_quantity;
            if ($line->stock_location_id === null || $taken <= 0) {
                continue;
            }

            $given = min($taken, $lacking->get($line->sale_line_id) ?? 0);
            $lacking->put($line->sale_line_id, ($lacking->get($line->sale_line_id) ?? 0) - $given);
            $restored->put($line->id, $given);
        }

        return $restored;
    }

    /**
     * The new lots of a transaction join those the sources of its fulfillment lines name.
     *
     * @param  Collection<string, SaleLine>  $lines  with their sources
     * @param  Collection<array-key, FulfillmentLine>  $fulfillmentLines
     */
    private function nameNewLots(Collection $lines, Collection $fulfillmentLines, InventoryTransaction $transaction, string $organizationId): void
    {
        $fulfillmentLines = $fulfillmentLines->keyBy('id');
        $newLots = $transaction->movements
            ->groupBy(function (InventoryMovement $movement) use ($fulfillmentLines): string {
                $line = $fulfillmentLines->get((string) $movement->metadata['sale_fulfillment_line_id']);

                return "{$line->sale_line_id}:{$line->stock_location_id}";
            })
            ->map(fn (Collection $movements): array => $movements->pluck('stock_id')->all())
            ->all();

        $this->saleSourceService->nameNewLots($lines, $newLots, $organizationId);
    }

    /**
     * What each fulfillment line lost on the way, in the sale line's base unit.
     *
     * @param  Collection<string, SaleLine>  $lines
     *
     * @throws SaleException If more is lost than a line hands over.
     *
     * @return Collection<string, int> keyed by fulfillment line id
     */
    private function lostOnTheWay(Fulfillment $fulfillment, Collection $lines, FulfillmentCompletionData $data, string $organizationId): Collection
    {
        $losses = $data->losses->groupBy('fulfillmentLineId');
        $fulfillmentLines = $this->fulfillmentLines($fulfillment, $organizationId)->toBase()->keyBy('id')->filter(fn (FulfillmentLine $line): bool => $losses->has($line->id));
        $lost = $fulfillmentLines->map(fn (FulfillmentLine $line): int => $this->saleSourceService->baseQuantity($lines->get($line->sale_line_id), $losses->get($line->id)->sum('quantity')));

        $exceeding = $fulfillmentLines->filter(fn (FulfillmentLine $line): bool => $lost->get($line->id) > $line->quantity);
        if ($exceeding->isNotEmpty()) {
            throw SaleException::lossExceedsLines($fulfillment->number, $exceeding->map(
                fn (FulfillmentLine $line): string => SaleSourceService::label($lines->get($line->sale_line_id)->item_sku, $lines->get($line->sale_line_id)->display_unit_code),
            )->unique()->values()->all());
        }

        return $lost;
    }

    /**
     * Goods that left the stock but never reached the customer: each line keeps what it lost, from
     * which lots and at what cost, and the sale owes the goods again. A sale that held its goods sets aside
     * again in the same warehouse what is there; what is not leaves the line's sources, for the
     * seller to source again.
     *
     * @param  Collection<string, SaleLine>  $lines
     * @param  Collection<string, int>  $lost  keyed by fulfillment line id, in the base unit
     *
     * @throws SaleException If a loss names a lot its line did not take, or less of it than is lost.
     */
    private function loseOnTheWay(Sale $sale, FulfillmentFlow $flow, Fulfillment $fulfillment, Collection $lines, Collection $lost, FulfillmentCompletionData $data, ?InventoryTransaction $out, string $organizationId): void
    {
        $fulfillmentLines = $this->fulfillmentLines($fulfillment, $organizationId)->toBase()->keyBy('id');
        $lots = $this->lostLots($fulfillment, $lines, $fulfillmentLines, $lost, $data->losses, $out);
        $costs = $lots->groupBy('fulfillment_line_id')->map(fn (Collection $lots): int => (int) $lots->sum('total_cost'));
        FulfillmentLineLoss::query()->insert($lots->map(fn (array $lot): array => [
            'id'              => (string) Str::uuid7(),
            'organization_id' => $organizationId,
            ...$lot,
            'created_at' => now(),
            'updated_at' => now(),
        ])->all());

        $heldAgain = $flow->blockReference($sale, $fulfillment) === null
            ? $this->holdAgain($sale, $fulfillment, $lines, $fulfillmentLines, $lost, $organizationId)
            : collect();

        foreach ($lost as $id => $quantity) {
            FulfillmentLine::query()
                ->where('organization_id', $organizationId)
                ->whereKey($id)
                ->update([
                    'lost_quantity'       => $quantity,
                    'lost_cost'           => $costs->get($id),
                    'held_again_quantity' => $heldAgain->get($id),
                ]);
        }

        $this->deliveryCounterService->uncount($sale, $lost->map(fn (int $quantity, string $id): array => [
            'sale_line_id'      => $fulfillmentLines->get($id)->sale_line_id,
            'stock_location_id' => $fulfillmentLines->get($id)->stock_location_id,
            'delivered'         => $quantity,
            'source_quantity'   => $heldAgain->has($id) ? $quantity - (int) $heldAgain->get($id) : 0,
        ])->values()->all(), $organizationId);

        $fulfillment->loss_reason = $data->lossReason;
        $fulfillment->save();
    }

    /**
     * Sets aside again, for the sale and in the same warehouse, what is there of the goods lost; a
     * closed warehouse sets aside nothing.
     *
     * @param  Collection<string, SaleLine>  $lines
     * @param  Collection<string, FulfillmentLine>  $fulfillmentLines  keyed by id
     * @param  Collection<string, int>  $lost  keyed by fulfillment line id, in the base unit
     * @return Collection<string, int> what was set aside again, keyed by fulfillment line id, for each line with a warehouse
     */
    private function holdAgain(Sale $sale, Fulfillment $fulfillment, Collection $lines, Collection $fulfillmentLines, Collection $lost, string $organizationId): Collection
    {
        $stocked = $fulfillmentLines->filter(fn (FulfillmentLine $line): bool => $line->stock_location_id !== null && $lost->has($line->id));
        $open = $this->catalogInterface->activeInventoryLocations($organizationId, $stocked->pluck('stock_location_id')->unique()->values());
        $wanted = $stocked->map(fn (FulfillmentLine $line): int => $open->has((string) $line->stock_location_id) ? $lost->get($line->id) : 0);
        $tracked = $this->catalogInterface->trackedInventoryItems($organizationId, $lines->pluck('catalog_item_id'));

        for ($attempt = 0; $attempt <= $wanted->count(); $attempt++) {
            $asked = $wanted->filter(fn (int $quantity): bool => $quantity > 0);
            if ($asked->isEmpty()) {
                break;
            }

            $movementLines = $asked->map(fn (int $quantity, string $id): FulfillmentLine => (clone $fulfillmentLines->get($id))->setAttribute('quantity', $quantity))->values();
            $transaction = $this->transaction($sale, $fulfillment, $lines, $movementLines, $tracked, TransactionType::Block, $sale, "sale_fulfillment:{$fulfillment->id}:complete:hold", $organizationId, keepsLots: false);

            if ($transaction === null) {
                break;
            }

            try {
                $held = $this->inventoryInterface->recordTransaction($transaction['payload'], ['movements'], $transaction['error_key_map']);
                $this->nameNewLots($lines, $fulfillmentLines, $held, $organizationId);

                break;
            } catch (InsufficientStockException $shortage) {
                foreach ($shortage->shortages() as $short) {
                    $line = $movementLines->get((int) $short['movement']);
                    $whole = (int) floor((float) $short['available']);
                    $available = $this->saleSourceService->baseQuantity($lines->get($line->sale_line_id), $whole);
                    $wanted->put($line->id, min($wanted->get($line->id), $available));
                }
            }
        }

        return $wanted;
    }

    /**
     * The lots the goods lost came from: those the losses name, then the last units each line took
     * out. Each keeps its exact share of the cost of its lot.
     *
     * @param  Collection<string, SaleLine>  $lines
     * @param  Collection<string, FulfillmentLine>  $fulfillmentLines  keyed by id
     * @param  Collection<string, int>  $lost  keyed by fulfillment line id, in the base unit
     * @param  Collection<int, FulfillmentLossData>  $losses
     *
     * @throws SaleException If a loss names a lot its line did not take, or less of it than is lost.
     *
     * @return Collection<int, array{fulfillment_line_id: string, out_movement_id: string, quantity: int, total_cost: int}>
     */
    private function lostLots(Fulfillment $fulfillment, Collection $lines, Collection $fulfillmentLines, Collection $lost, Collection $losses, ?InventoryTransaction $out): Collection
    {
        $movements = collect($out?->movements)->sortByDesc('id')->groupBy(fn (InventoryMovement $movement): string => (string) $movement->metadata['sale_fulfillment_line_id']);
        $named = $losses->whereNotNull('stockId')->groupBy('fulfillmentLineId');
        $lots = collect();
        $outside = [];

        foreach ($lost as $id => $quantity) {
            $line = $lines->get($fulfillmentLines->get($id)->sale_line_id);
            $taken = $movements->get($id, collect())->keyBy('stock_id');
            $perLot = $named->get($id, collect())->mapWithKeys(fn (FulfillmentLossData $loss): array => [(string) $loss->stockId => $this->saleSourceService->baseQuantity($line, $loss->quantity)]);
            if ($perLot->contains(fn (int $quantity, string $stockId): bool => $quantity > ($taken->get($stockId)->quantity ?? 0))) {
                $outside[] = SaleSourceService::label($line->item_sku, $line->display_unit_code);

                continue;
            }

            $unnamed = $quantity - (int) $perLot->sum();
            foreach ($taken as $stockId => $movement) {
                $last = min($unnamed, $movement->quantity - $perLot->get($stockId, 0));
                $unnamed -= $last;
                $perLot->put($stockId, $perLot->get($stockId, 0) + $last);
            }

            foreach ($perLot->filter() as $stockId => $lostQuantity) {
                /** @var InventoryMovement $movement */
                $movement = $taken->get($stockId);
                $lots->push([
                    'fulfillment_line_id' => $id,
                    'out_movement_id'     => $movement->id,
                    'quantity'            => $lostQuantity,
                    'total_cost'          => CostBreakdown::cost(ProportionalSplit::pieces((array) $movement->cost_breakdown, held: $movement->quantity, taken: 0, taking: $lostQuantity)),
                ]);
            }
        }

        if ($outside !== []) {
            throw SaleException::lossOutsideLots($fulfillment->number, array_values(array_unique($outside)));
        }

        return $lots;
    }

    /**
     * At confirmation of a mode that hands everything over at once: one completed fulfillment from
     * the sale's sources, every untracked line whole with no warehouse. Assumes the caller's
     * transaction and lock.
     *
     * @throws SaleException If a warehouse is unavailable or the stock is short.
     */
    public function deliverSale(Sale $sale, string $organizationId): void
    {
        $flow = $sale->mode->flow();
        $lines = $this->saleSourceService->linesWithSources($sale, $organizationId)->keyBy('id');
        $tracked = $this->catalogInterface->trackedInventoryItems($organizationId, $lines->pluck('catalog_item_id'));
        $rows = $lines->flatMap(fn (SaleLine $line): array => $tracked->has($line->catalog_item_id)
            ? $line->sources->map(fn (SaleLineSource $source): array => [
                'sale_line_id'      => $line->id,
                'stock_location_id' => $source->stock_location_id,
                'quantity'          => $source->quantity - $source->delivered_quantity,
                'stock_ids'         => $source->stock_ids,
            ])->filter(fn (array $row): bool => $row['quantity'] > 0)->all()
            : [['sale_line_id' => $line->id, 'stock_location_id' => null, 'quantity' => $line->quantity - $line->delivered_quantity, 'stock_ids' => null]],
        )->filter(fn (array $row): bool => $row['quantity'] > 0)->values()->all();

        $fulfillment = Fulfillment::query()->create([
            'organization_id' => $organizationId,
            'sale_id'         => $sale->id,
            'number'          => BusinessNumberService::next('sale_fulfillment'),
            'status'          => FulfillmentStatus::Ready,
            'ready_at'        => now(),
            'ready_by'        => $this->currentMemberRoleId(),
            'created_by'      => $this->currentMemberRoleId(),
        ]);
        $this->insertLines($fulfillment, $rows);

        $this->takeOut($sale, $flow, $fulfillment, $lines, $sale, isFromBlocked: false, idempotencyKey: "sale:{$sale->id}:confirm", organizationId: $organizationId, errorsOnSaleSources: true);
    }

    /**
     * Whether goods of the sale moved in the stock: a ready or completed fulfillment took or blocked
     * some from a warehouse, or confirmation blocked some the sale still holds.
     */
    public function hasMovedStock(Sale $sale, string $organizationId): bool
    {
        $handledOver = FulfillmentLine::query()
            ->where('sale_fulfillment_lines.organization_id', $organizationId)
            ->whereNotNull('sale_fulfillment_lines.stock_location_id')
            ->whereExists(fn ($query) => $query->from('sale_fulfillments')
                ->where('sale_fulfillments.organization_id', $organizationId)
                ->whereColumn('sale_fulfillments.id', 'sale_fulfillment_lines.fulfillment_id')
                ->where('sale_fulfillments.sale_id', $sale->id)
                ->whereIn('sale_fulfillments.status', [FulfillmentStatus::Ready->value, FulfillmentStatus::Completed->value]))
            ->exists();

        if ($handledOver || $sale->confirmed_at === null || $sale->mode->flow()->confirmationTransactionType() === null) {
            return $handledOver;
        }

        return SaleLineSource::query()
            ->where('sale_line_sources.organization_id', $organizationId)
            ->whereColumn('sale_line_sources.delivered_quantity', '<', 'sale_line_sources.quantity')
            ->whereExists(fn ($query) => $query->from('sale_lines')
                ->where('sale_lines.organization_id', $organizationId)
                ->whereColumn('sale_lines.id', 'sale_line_sources.sale_line_id')
                ->where('sale_lines.sale_id', $sale->id))
            ->exists();
    }

    /**
     * @param  Collection<string, SaleLine>  $lines  keyed by id, with their sources
     *
     * @throws SaleException If the stock is short.
     *
     * @return InventoryTransaction|null null when no stock moved
     */
    private function takeOut(Sale $sale, FulfillmentFlow $flow, Fulfillment $fulfillment, Collection $lines, Model $reference, bool $isFromBlocked, string $idempotencyKey, string $organizationId, bool $errorsOnSaleSources = false): ?InventoryTransaction
    {
        $fulfillmentLines = $this->fulfillmentLines($fulfillment, $organizationId);
        $tracked = $this->catalogInterface->trackedInventoryItems($organizationId, $lines->pluck('catalog_item_id'));
        $transaction = $this->transaction($sale, $fulfillment, $lines, $fulfillmentLines, $tracked, TransactionType::Out, $reference, $idempotencyKey, $organizationId, $isFromBlocked, $errorsOnSaleSources);
        $recorded = $this->record($sale, $transaction, ['movements']);

        if ($recorded !== null) {
            $this->keepCosts($recorded, $organizationId);
        }
        $this->deliveryCounterService->count($sale, $fulfillmentLines->map(fn (FulfillmentLine $line): array => [
            'sale_line_id'      => $line->sale_line_id,
            'stock_location_id' => $line->stock_location_id,
            'quantity'          => $line->quantity,
        ])->all(), raisesSources: !$flow->sellerWritesSources(), organizationId: $organizationId);

        $fulfillment->status = FulfillmentStatus::Completed;
        $fulfillment->out_transaction_id = $recorded?->id;
        $fulfillment->completed_at = now();
        $fulfillment->completed_by = $this->currentMemberRoleId();
        $fulfillment->save();

        return $recorded;
    }

    /**
     * One movement per line with a warehouse; inventory's field errors point at the fulfillment's
     * `lines.*`, or at the sale's `lines.*.sources.*` when the sale's own request hands it over. The
     * transaction names its fulfillment, whatever reference it is under, and each movement its line,
     * so its cost can be kept. Of what the sale blocked, the lots other ready fulfillments name stay.
     *
     * @param  Collection<string, SaleLine>  $lines
     * @param  Collection<int, FulfillmentLine>  $fulfillmentLines
     * @param  Collection<string, string>  $tracked
     * @return array{payload: array<string, mixed>, error_key_map: array<string, string>, movements: list<array{line: SaleLine, stock_location_id: string}>}|null
     */
    private function transaction(Sale $sale, Fulfillment $fulfillment, Collection $lines, Collection $fulfillmentLines, Collection $tracked, TransactionType $type, Model $reference, string $idempotencyKey, string $organizationId, bool $isFromBlocked = false, bool $errorsOnSaleSources = false, bool $keepsLots = true, array $metadata = []): ?array
    {
        $stocked = $fulfillmentLines->values()->filter(fn (FulfillmentLine $line): bool => $line->stock_location_id !== null);
        if ($keepsLots) {
            // a line that names its lots can take nothing else
            $stocked = $stocked->sortBy(fn (FulfillmentLine $line): bool => $line->stock_ids === null);
        }
        $locations = $this->saleSourceService->inventoryLocations($stocked->pluck('stock_location_id'), $organizationId);
        $linePositions = $lines->keys()->flip();
        $leaveBlocked = $isFromBlocked || $type === TransactionType::Release
            ? $this->saleSourceService->lotsNamedByReadyFulfillments($sale, $organizationId, exceptFulfillmentId: $fulfillment->id)
            : [];
        $movements = [];
        $sources = [];
        $errorKeyMap = [];

        foreach ($stocked as $index => $fulfillmentLine) {
            /** @var SaleLine $line */
            $line = $lines->get($fulfillmentLine->sale_line_id);
            $movementIndex = count($movements);
            $movements[] = [
                'item_id'     => $tracked->get($line->catalog_item_id),
                'location_id' => $locations->get((string) $fulfillmentLine->stock_location_id),
                'quantity'    => $this->masterInterface->convertUnitFromBase((string) $fulfillmentLine->quantity, $line->display_unit_code)['amount'],
                'unit_code'   => $line->display_unit_code,
                'metadata'    => ['sale_fulfillment_line_id' => $fulfillmentLine->id],
                ...($type === TransactionType::Out ? ['type' => MovementType::Out->value, 'is_from_blocked' => $isFromBlocked] : []),
                ...($fulfillmentLine->stock_ids === null || !$keepsLots ? [] : ['strategy' => DeductionStrategy::Manual->value, 'stock_ids' => $fulfillmentLine->stock_ids]),
                ...($leaveBlocked === [] ? [] : ['leave_blocked' => $leaveBlocked]),
            ];
            $sources[] = ['line' => $line, 'stock_location_id' => (string) $fulfillmentLine->stock_location_id];

            $path = $errorsOnSaleSources
                ? "lines.{$linePositions->get($line->id)}.sources.".$line->sources->values()->search(fn (SaleLineSource $source): bool => $source->stock_location_id === $fulfillmentLine->stock_location_id)
                : "lines.{$index}";
            foreach (['quantity' => 'quantity', 'location_id' => 'stock_location_id', 'stock_ids' => 'stock_ids', 'strategy' => 'stock_ids'] as $field => $target) {
                $errorKeyMap["movements.{$movementIndex}.{$field}"] = "{$path}.{$target}";
            }
            $errorKeyMap["movements.{$movementIndex}.item_id"] = $errorsOnSaleSources ? "lines.{$linePositions->get($line->id)}.catalog_item_id" : "lines.{$index}.sale_line_id";
        }

        if ($movements === []) {
            return null;
        }

        return [
            'payload' => [
                'idempotency_key'  => $idempotencyKey,
                'metadata'         => ['sale_fulfillment_id' => $fulfillment->id, ...$metadata],
                'reference_type'   => $reference->getMorphClass(),
                'reference_id'     => (string) $reference->getKey(),
                'transaction_type' => $type,
                'movements'        => $movements,
            ],
            'error_key_map' => $errorKeyMap,
            'movements'     => $sources,
        ];
    }

    /**
     * @param  array{payload: array<string, mixed>, error_key_map: array<string, string>, movements: list<array{line: SaleLine, stock_location_id: string}>}|null  $transaction
     * @param  array<int, string>  $with
     *
     * @throws SaleException If the stock is short.
     */
    private function record(Sale $sale, ?array $transaction, array $with = []): ?InventoryTransaction
    {
        if ($transaction === null) {
            return null;
        }

        try {
            return $this->inventoryInterface->recordTransaction($transaction['payload'], $with, $transaction['error_key_map']);
        } catch (InsufficientStockException $shortage) {
            throw $this->saleSourceService->stockShort($sale, $transaction, $shortage);
        }
    }

    /** Each fulfillment line keeps the cost of the movements that took its goods out. */
    private function keepCosts(InventoryTransaction $transaction, string $organizationId): void
    {
        $costs = $transaction->movements
            ->groupBy(fn (InventoryMovement $movement): string => (string) ($movement->metadata['sale_fulfillment_line_id'] ?? ''))
            ->forget('')
            ->map(fn (Collection $movements): int => (int) $movements->sum('total_cost'));

        if ($costs->isEmpty()) {
            return;
        }

        $values = $costs->map(fn (): string => '(?::uuid, ?::bigint)')->implode(', ');
        $bindings = $costs->flatMap(fn (int $cost, string $id): array => [$id, $cost])->values()->all();

        DB::update(
            "UPDATE sale_fulfillment_lines SET total_cost = costs.total_cost FROM (VALUES {$values}) AS costs(id, total_cost) WHERE sale_fulfillment_lines.organization_id = ? AND sale_fulfillment_lines.id = costs.id",
            [...$bindings, $organizationId],
        );
    }

    /**
     * Checks a fulfillment's lines against the sale now: a warehouse for each tracked item, an active
     * one, within the line's sources when the mode says so, and never more than is left to deliver
     * once the other ready fulfillments are counted.
     *
     * @param  Collection<string, SaleLine>  $lines  keyed by id, with their sources
     * @param  list<FulfillmentRow>  $rows
     *
     * @throws SaleException
     *
     * @return Collection<string, string> inventory item ids keyed by catalog item id
     */
    private function assertRows(Sale $sale, FulfillmentFlow $flow, Collection $lines, array $rows, ?string $fulfillmentId, string $organizationId): Collection
    {
        $rows = collect($rows);
        $tracked = $this->catalogInterface->trackedInventoryItems($organizationId, $lines->pluck('catalog_item_id'));
        $label = fn (string $lineId): string => SaleSourceService::label($lines->get($lineId)->item_sku, $lines->get($lineId)->display_unit_code);
        $isTracked = fn (array $row): bool => $tracked->has($lines->get($row['sale_line_id'])->catalog_item_id);
        $labels = fn (Collection $rows): array => $rows->pluck('sale_line_id')->unique()->map($label)->values()->all();

        $missing = $rows->filter(fn (array $row): bool => $isTracked($row) && $row['stock_location_id'] === null);
        if ($missing->isNotEmpty()) {
            throw SaleException::fulfillmentWarehousesMissing($labels($missing));
        }

        $untracked = $rows->filter(fn (array $row): bool => !$isTracked($row) && $row['stock_location_id'] !== null);
        if ($untracked->isNotEmpty()) {
            throw SaleException::sourcesOnUntrackedItems($labels($untracked));
        }

        $this->saleSourceService->assertWarehousesActive($rows->pluck('stock_location_id')->filter()->values(), $organizationId);
        $held = $this->saleSourceService->heldByReadyFulfillments($sale, $organizationId, exceptFulfillmentId: $fulfillmentId);

        if ($flow->fulfillmentsTakeFromSources()) {
            $outside = $rows->filter(fn (array $row): bool => $isTracked($row)
                && !$lines->get($row['sale_line_id'])->sources->contains('stock_location_id', $row['stock_location_id']));
            if ($outside->isNotEmpty()) {
                throw SaleException::fulfillmentOutsideSources($labels($outside));
            }

            $overSource = $rows->filter(fn (array $row): bool => $row['stock_location_id'] !== null)
                ->groupBy(fn (array $row): string => "{$row['sale_line_id']}:{$row['stock_location_id']}")
                ->filter(function (Collection $group, string $key) use ($lines, $held): bool {
                    [$lineId, $locationId] = explode(':', $key);
                    /** @var SaleLineSource $source */
                    $source = $lines->get($lineId)->sources->firstWhere('stock_location_id', $locationId);

                    return $group->sum('quantity') + ($held['by_source'][$key] ?? 0) > $source->quantity - $source->delivered_quantity;
                });
            if ($overSource->isNotEmpty()) {
                throw SaleException::fulfillmentExceedsLeft($labels($overSource->flatten(1)));
            }
        }

        $overLine = $rows->groupBy('sale_line_id')->filter(function (Collection $group, string $lineId) use ($lines, $held): bool {
            $line = $lines->get($lineId);

            return $group->sum('quantity') + ($held['by_line'][$lineId] ?? 0) > $line->quantity - $line->delivered_quantity;
        });
        if ($overLine->isNotEmpty()) {
            throw SaleException::fulfillmentExceedsLeft($overLine->keys()->map($label)->values()->all());
        }

        return $tracked;
    }

    /**
     * @param  Collection<string, SaleLine>  $lines
     * @return list<FulfillmentRow>
     */
    private function rows(Collection $lines, FulfillmentData $data): array
    {
        return $data->lines->map(fn (FulfillmentLineData $line): array => [
            'sale_line_id'      => $line->saleLineId,
            'stock_location_id' => $line->stockLocationId,
            'quantity'          => $this->saleSourceService->baseQuantity($lines->get($line->saleLineId), $line->quantity),
            'stock_ids'         => $line->stockIds,
        ])->values()->all();
    }

    /** @param list<FulfillmentRow> $rows */
    private function insertLines(Fulfillment $fulfillment, array $rows): void
    {
        $now = now();

        FulfillmentLine::query()->insert(array_map(fn (array $row): array => [
            'id'                => (string) Str::uuid7(),
            'organization_id'   => $fulfillment->organization_id,
            'fulfillment_id'    => $fulfillment->id,
            'sale_line_id'      => $row['sale_line_id'],
            'stock_location_id' => $row['stock_location_id'],
            'quantity'          => $row['quantity'],
            'stock_ids'         => $row['stock_ids'] === null ? null : json_encode($row['stock_ids'], JSON_THROW_ON_ERROR),
            'created_at'        => $now,
            'updated_at'        => $now,
        ], $rows));
    }

    /** @return Collection<int, FulfillmentLine> */
    private function fulfillmentLines(Fulfillment $fulfillment, string $organizationId): Collection
    {
        return FulfillmentLine::query()
            ->where('organization_id', $organizationId)
            ->where('fulfillment_id', $fulfillment->id)
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();
    }

    /** @throws SaleException If the sale is not active or its mode takes no fulfillment. */
    private function flowTakingFulfillments(Sale $sale): FulfillmentFlow
    {
        $flow = $sale->mode->flow();

        if (!$flow->takesFulfillments()) {
            throw SaleException::fulfillmentsNotTaken($sale->number, $sale->mode->value);
        }
        if ($sale->status !== SaleStatus::Active) {
            throw SaleException::saleNotActive($sale->number, $sale->status->value);
        }

        return $flow;
    }

    /** @throws SaleException If the fulfillment is not in the status the gesture needs. */
    private function lockedFulfillment(Sale $sale, Fulfillment $fulfillment, FulfillmentStatus $expected, string $organizationId): Fulfillment
    {
        /** @var Fulfillment $locked */
        $locked = Fulfillment::query()
            ->where('organization_id', $organizationId)
            ->where('sale_id', $sale->id)
            ->whereKey($fulfillment->id)
            ->lockForUpdate()
            ->firstOrFail();

        if ($locked->status !== $expected) {
            throw SaleException::fulfillmentNotInStatus($locked->number, $locked->status->value, $expected->value);
        }

        return $locked;
    }
}
