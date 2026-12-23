<?php

declare(strict_types=1);

namespace Lahatre\Catalog\Services;

use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Lahatre\Billing\Services\EntitlementService;
use Lahatre\Catalog\Data\StockAdjustmentData;
use Lahatre\Catalog\Data\StockAdjustmentFilterData;
use Lahatre\Catalog\Data\StockAdjustmentLineData;
use Lahatre\Catalog\Enums\CatalogItemType;
use Lahatre\Catalog\Enums\StockAdjustmentMode;
use Lahatre\Catalog\Exceptions\StockAdjustmentException;
use Lahatre\Catalog\Models\CatalogItem;
use Lahatre\Catalog\Models\StockAdjustment;
use Lahatre\Catalog\Models\StockAdjustmentLine;
use Lahatre\Catalog\Models\StockLocation;
use Lahatre\Inventory\Contracts\InventoryInterface;
use Lahatre\Inventory\Enums\DeductionStrategy;
use Lahatre\Inventory\Enums\MovementType;
use Lahatre\Inventory\Enums\TransactionType;
use Lahatre\Inventory\Exceptions\InsufficientStockException;
use Lahatre\Inventory\Models\InventoryItem;
use Lahatre\Inventory\Models\InventoryLocation;
use Lahatre\Inventory\Models\InventoryMovement;
use Lahatre\Inventory\Models\InventoryTransaction;
use Lahatre\Master\Contracts\MasterInterface;
use Lahatre\Master\Models\Unit;
use Lahatre\Organization\Contracts\OrganizationInterface;
use Lahatre\Shared\Support\Decimal;

/**
 * Corrects the stock of items in stock locations. See the
 * [spec](../../docs/specs/stock-adjustment.md).
 *
 * @phpstan-type Target array{line: StockAdjustmentLineData, catalog_item: CatalogItem, inventory_item: InventoryItem, inventory_location: InventoryLocation}
 * @phpstan-type Change array{line: StockAdjustmentLineData, catalog_item: CatalogItem, inventory_item: InventoryItem, inventory_location: InventoryLocation, before: int, after: int}
 */
final readonly class StockAdjustmentService
{
    public function __construct(
        private InventoryInterface $inventoryInterface,
        private MasterInterface $masterInterface,
        private OrganizationInterface $organizationInterface,
        private EntitlementService $entitlements,
    ) {}

    /**
     * Applies the adjustment at once, all its lines or none.
     *
     * @throws StockAdjustmentException If lines are refused, all of them named together.
     */
    public function create(StockAdjustmentData $data): StockAdjustment
    {
        return DB::transaction(function () use ($data): StockAdjustment {
            $changes = $this->resolveChanges($data, $this->resolveTargets($data));
            $currencyCode = $this->organizationInterface->functionalCurrency(currentOrganizationId())->code;

            $adjustment = StockAdjustment::create([
                'organization_id' => currentOrganizationId(),
                'mode'            => $data->mode,
                'reason'          => $data->reason,
                'created_by'      => authContext()->memberRole()?->getKey(),
            ]);
            $transaction = $this->moveStock($adjustment, $changes, $currencyCode);
            $adjustment->update(['inventory_transaction_id' => $transaction?->id]);
            $this->insertLines($adjustment, $changes, $transaction, $currencyCode);

            return $adjustment;
        });
    }

    public function paginate(StockAdjustmentFilterData $filters): CursorPaginator
    {
        $query = StockAdjustment::query()->where('organization_id', currentOrganizationId());

        return stableCursorPaginate($query, $filters, tieBreakerColumn: 'catalog_stock_adjustments.id');
    }

    public function retrieve(StockAdjustment $adjustment): StockAdjustment
    {
        return StockAdjustment::query()
            ->where('organization_id', currentOrganizationId())
            ->whereKey($adjustment->id)
            ->firstOrFail();
    }

    /**
     * The stock each line is about.
     *
     * @return list<Target>
     */
    private function resolveTargets(StockAdjustmentData $data): array
    {
        // shared locks: none of these is deactivated meanwhile, and sales keep going
        $locations = StockLocation::query()
            ->where('organization_id', currentOrganizationId())
            ->whereIn('id', $data->lines->pluck('stockLocationId')->unique())
            ->with('inventoryLocation')->sharedLock()->get()->keyBy('id');
        $catalogItems = CatalogItem::query()
            ->where('organization_id', currentOrganizationId())
            ->whereIn('id', $data->lines->pluck('catalogItemId')->unique())
            ->with('inventoryItem')->sharedLock()->get()->keyBy('id');
        $units = $this->masterInterface->units($data->lines->pluck('unitCode'));

        $targets = [];
        $errors = [];
        $seen = [];

        foreach ($data->lines as $index => $line) {
            $location = $locations->get($line->stockLocationId)?->inventoryLocation;
            $catalogItem = $catalogItems->get($line->catalogItemId);
            $inventoryItem = $catalogItem?->inventoryItem;

            $refusal = $this->targetRefusal($location, $catalogItem, $inventoryItem, $units->get($line->unitCode));
            if (isset($seen[$line->stockLocationId][$line->catalogItemId])) {
                $refusal ??= 'duplicate_line';
            }
            $seen[$line->stockLocationId][$line->catalogItemId] = true;

            if ($refusal !== null) {
                $errors[] = $this->error($index, $line, $refusal);
                continue;
            }

            $targets[] = ['line' => $line, 'catalog_item' => $catalogItem, 'inventory_item' => $inventoryItem, 'inventory_location' => $location];
        }

        $this->refuse($errors);

        if ($catalogItems->contains(fn (CatalogItem $item): bool => $item->item_type === CatalogItemType::Bundle)) {
            $this->entitlements->authorize(currentOrganizationId(), 'catalog.bundle_assembly');
        }

        return $targets;
    }

    private function targetRefusal(?InventoryLocation $location, ?CatalogItem $catalogItem, ?InventoryItem $inventoryItem, ?Unit $unit): ?string
    {
        return match (true) {
            $location === null                                                => 'location_invalid',
            !$location->is_active                                             => 'location_inactive',
            $catalogItem === null || $inventoryItem === null                  => 'catalog_item_invalid',
            !$catalogItem->item_type->isStockable()                           => 'catalog_item_invalid',
            !$catalogItem->is_active                                          => 'catalog_item_invalid',
            !$inventoryItem->stock_tracking_enabled                           => 'catalog_item_tracking_disabled',
            $unit === null || $unit->group_id !== $catalogItem->unit_group_id => 'unit_invalid',
            default                                                           => null,
        };
    }

    /**
     * What each line changes, in base units.
     *
     * @param  list<Target>  $targets
     * @return list<Change>
     */
    private function resolveChanges(StockAdjustmentData $data, array $targets): array
    {
        $onHand = $this->inventoryInterface->lockOnHand(
            collect($targets)->mapToGroups(fn (array $target): array => [$target['inventory_location']->id => $target['inventory_item']->id])->toArray(),
        );
        $changes = [];
        $errors = [];

        foreach ($targets as $index => $target) {
            $line = $target['line'];
            $before = $onHand[$target['inventory_location']->id][$target['inventory_item']->id] ?? 0;
            $quantity = (int) $this->inBase((string) $line->quantity, $line->unitCode);
            $after = $data->mode === StockAdjustmentMode::Relative ? $before + $quantity : $quantity;

            $refusal = $this->changeRefusal($line, $before, $after);
            if ($refusal !== null) {
                $errors[] = $this->error($index, $line, $refusal, ['on_hand' => $this->inLineUnit($line, (string) $before), 'unit_code' => $line->unitCode]);
                continue;
            }

            $changes[] = [...$target, 'before' => $before, 'after' => $after];
        }

        $this->refuse($errors);

        return $changes;
    }

    private function changeRefusal(StockAdjustmentLineData $line, int $before, int $after): ?string
    {
        // the stock is a whole number of base units: 0.8333333333 dozen shown is 10 pieces
        $isExpected = $line->expectedQuantity === null
            || (int) bcadd($this->inBase($line->expectedQuantity, $line->unitCode), '0.5', 0) === $before;
        // goods entering where there are none have no average cost to take
        $needsCost = $before === 0 && $after > 0;

        return match (true) {
            !$isExpected                             => 'stock_changed',
            $after < 0                               => 'quantity_below_zero',
            $needsCost && $line->totalCost === null  => 'cost_required',
            !$needsCost && $line->totalCost !== null => 'cost_not_needed',
            default                                  => null,
        };
    }

    /**
     * Records the lines that change something as one inventory transaction, null when none does.
     *
     * @param  list<Change>  $changes
     *
     * @throws StockAdjustmentException If the lots a line names do not hold enough goods.
     */
    private function moveStock(StockAdjustment $adjustment, array $changes, string $currencyCode): ?InventoryTransaction
    {
        $movements = [];
        $lineIndexes = [];
        $errorKeyMap = [];

        foreach ($changes as $index => $change) {
            if ($change['before'] === $change['after']) {
                continue;
            }

            foreach (['quantity' => 'quantity', 'stock_ids' => 'stock_ids', 'strategy' => 'stock_ids', 'expiration_date' => 'expiration_date', 'expiration_unknown' => 'expiration_unknown', 'total_cost' => 'total_cost'] as $field => $lineField) {
                $errorKeyMap['movements.'.count($movements).".{$field}"] = "lines.{$index}.{$lineField}";
            }
            $movements[] = $this->movement($change, $currencyCode);
            $lineIndexes[] = $index;
        }

        if ($movements === []) {
            return null;
        }

        try {
            return $this->inventoryInterface->recordTransaction([
                'idempotency_key'  => $adjustment->id,
                'reference_type'   => $adjustment->getMorphClass(),
                'reference_id'     => $adjustment->id,
                'transaction_type' => TransactionType::Adjustment->value,
                'movements'        => $movements,
            ], ['movements'], $errorKeyMap);
        } catch (InsufficientStockException $exception) {
            throw StockAdjustmentException::linesRefused(array_map(function (array $shortage) use ($changes, $lineIndexes): array {
                $index = $lineIndexes[(int) $shortage['movement']];
                $line = $changes[$index]['line'];

                return $this->error($index, $line, 'lots_short', [
                    'requested' => $this->inLineUnit($line, $shortage['requested']),
                    'available' => $this->inLineUnit($line, $shortage['available']),
                    'unit_code' => $line->unitCode,
                ]);
            }, $exception->shortages()));
        }
    }

    /**
     * @param  Change  $change
     * @return array<string, mixed>
     */
    private function movement(array $change, string $currencyCode): array
    {
        $line = $change['line'];
        $movement = [
            'item_id'     => $change['inventory_item']->id,
            'location_id' => $change['inventory_location']->id,
            // in base units: what remains may not be whole in the unit of the line
            'quantity'          => $change['after'],
            'expected_quantity' => $change['before'],
            'unit_code'         => $change['inventory_item']->base_unit_code,
        ];

        if ($change['after'] < $change['before']) {
            return $line->stockIds === []
                ? $movement
                : [...$movement, 'strategy' => DeductionStrategy::Manual->value, 'stock_ids' => $line->stockIds];
        }

        return [
            ...$movement,
            'expiration_date'    => $line->expirationDate,
            'expiration_unknown' => $line->expirationUnknown,
            ...($line->totalCost === null ? [] : ['total_cost' => $line->totalCost, 'currency_code' => $currencyCode]),
        ];
    }

    /** @param list<Change> $changes */
    private function insertLines(StockAdjustment $adjustment, array $changes, ?InventoryTransaction $transaction, string $currencyCode): void
    {
        $costs = collect($transaction === null ? [] : $transaction->movements)
            ->groupBy(fn (InventoryMovement $movement): string => $this->stockKey($movement->location_id, $movement->item_id))
            ->map(fn (Collection $movements): int => (int) $movements->sum(
                fn (InventoryMovement $movement): int => $movement->movement_type === MovementType::In ? $movement->total_cost : -$movement->total_cost,
            ));

        $rows = [];
        foreach ($changes as $position => $change) {
            $rows[] = [
                'id'                  => (string) Str::uuid7(),
                'organization_id'     => $adjustment->organization_id,
                'stock_adjustment_id' => $adjustment->id,
                'stock_location_id'   => $change['line']->stockLocationId,
                'catalog_item_type'   => $change['catalog_item']->item_type,
                'catalog_item_id'     => $change['line']->catalogItemId,
                'position'            => $position,
                'quantity_before'     => $change['before'],
                'quantity_after'      => $change['after'],
                'display_unit_code'   => $change['line']->unitCode,
                'cost'                => $costs->get($this->stockKey($change['inventory_location']->id, $change['inventory_item']->id), 0),
                'currency_code'       => $currencyCode,
            ];
        }

        StockAdjustmentLine::insert($rows);
    }

    private function inBase(string $quantity, string $unitCode): string
    {
        return $this->masterInterface->convertUnitToBase($quantity, $unitCode)['amount'];
    }

    private function inLineUnit(StockAdjustmentLineData $line, string $quantity): string
    {
        return Decimal::normalize($this->masterInterface->convertUnitFromBase($quantity, $line->unitCode)['amount']);
    }

    private function stockKey(string $inventoryLocationId, string $inventoryItemId): string
    {
        return "{$inventoryLocationId}:{$inventoryItemId}";
    }

    /**
     * @param  array<string, string>  $context
     * @return array{line: int, code: string, context: array<string, string>}
     */
    private function error(int $index, StockAdjustmentLineData $line, string $code, array $context = []): array
    {
        return [
            'line'    => $index,
            'code'    => $code,
            'context' => ['stock_location_id' => $line->stockLocationId, 'catalog_item_id' => $line->catalogItemId, ...$context],
        ];
    }

    /** @param list<array{line: int, code: string, context: array<string, string>}> $errors */
    private function refuse(array $errors): void
    {
        if ($errors !== []) {
            throw StockAdjustmentException::linesRefused($errors);
        }
    }
}
