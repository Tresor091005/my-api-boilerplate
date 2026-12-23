<?php

declare(strict_types=1);

namespace Lahatre\Catalog\Services;

use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Lahatre\Billing\Services\EntitlementService;
use Lahatre\Catalog\Data\BundleStockOperationComponentData;
use Lahatre\Catalog\Data\BundleStockOperationData;
use Lahatre\Catalog\Data\BundleStockOperationFilterData;
use Lahatre\Catalog\Enums\BundleStockOperationStatus;
use Lahatre\Catalog\Enums\BundleStockOperationType;
use Lahatre\Catalog\Exceptions\BundleException;
use Lahatre\Catalog\Models\Bundle;
use Lahatre\Catalog\Models\BundleItem;
use Lahatre\Catalog\Models\BundleStockOperation;
use Lahatre\Catalog\Models\CatalogItem;
use Lahatre\Catalog\Models\StockLocation;
use Lahatre\Inventory\Contracts\InventoryInterface;
use Lahatre\Inventory\Enums\DeductionStrategy;
use Lahatre\Inventory\Enums\MovementType;
use Lahatre\Inventory\Enums\TransactionType;
use Lahatre\Inventory\Models\InventoryItem;
use Lahatre\Inventory\Models\InventoryLocation;
use Lahatre\Inventory\Models\InventoryMovement;
use Lahatre\Inventory\Models\InventoryTransaction;
use Lahatre\Inventory\Services\CostBreakdown;
use Lahatre\Inventory\Validation\LotExpirationRules;
use Lahatre\Master\Contracts\MasterInterface;
use Lahatre\Shared\Support\ProportionalSplit;

final readonly class BundleStockOperationService
{
    public function __construct(
        private InventoryInterface $inventoryInterface,
        private MasterInterface $masterInterface,
        private EntitlementService $entitlements,
    ) {}

    /**
     * Create an unexecuted bundle stock operation draft.
     *
     * The caller owns HTTP authorization and organization context. This method
     * snapshots the current composition but does not mutate inventory.
     */
    public function create(Bundle $bundle, BundleStockOperationData $data): BundleStockOperation
    {
        $organizationId = currentOrganizationId();

        return DB::transaction(function () use ($bundle, $data, $organizationId): BundleStockOperation {
            $this->entitlements->authorize($organizationId, 'catalog.bundle_assembly');
            $lockedBundle = $this->lockBundleWithEvidence($bundle, $organizationId);
            $prepared = $this->validateAndPrepareOperation($lockedBundle, $data);

            $operation = new BundleStockOperation;
            $operation->forceFill([
                'id'                   => (string) Str::uuid7(),
                'organization_id'      => $organizationId,
                'bundle_id'            => $lockedBundle->id,
                'type'                 => $data->type,
                'status'               => BundleStockOperationStatus::Draft,
                'quantity'             => $data->quantity,
                'location_id'          => $data->locationId,
                'payload'              => $data->toPayload(),
                'composition_snapshot' => $prepared['snapshot'],
            ])->save();

            return $operation;
        });
    }

    /**
     * Complete a bundle stock operation draft.
     *
     * The operation owns one transaction that contains the outgoing and
     * incoming inventory transactions. Inventory is unchanged when any
     * validation or movement fails.
     */
    public function complete(Bundle $bundle, string $operationId): BundleStockOperation
    {
        $organizationId = currentOrganizationId();

        return DB::transaction(function () use ($bundle, $operationId, $organizationId): BundleStockOperation {
            $lockedBundle = $this->lockBundleWithEvidence($bundle, $organizationId);
            /** @var BundleStockOperation $operation */
            $operation = BundleStockOperation::query()
                ->where('organization_id', $organizationId)
                ->where('bundle_id', $lockedBundle->id)
                ->whereKey($operationId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($operation->status === BundleStockOperationStatus::Completed) {
                return $operation;
            }

            // a draft created on a plan with assembly cannot be completed after leaving it
            $this->entitlements->authorize($organizationId, 'catalog.bundle_assembly');

            $data = BundleStockOperationData::fromArray($operation->payload);
            $prepared = $this->validateAndPrepareOperation($lockedBundle, $data, $operation);
            $inventoryLocationId = $prepared['stockLocation']->inventoryLocation->id;

            $outTransaction = $this->recordOutgoingTransaction($lockedBundle, $operation, $data, $inventoryLocationId);
            $inTransaction = $this->recordIncomingTransaction($lockedBundle, $operation, $data, $inventoryLocationId, $outTransaction->movements);

            $operation->forceFill([
                'status'             => BundleStockOperationStatus::Completed,
                'out_transaction_id' => $outTransaction->id,
                'in_transaction_id'  => $inTransaction?->id,
                'completed_at'       => now(),
                'completed_by'       => authContext()->memberRole()?->getKey(),
            ])->save();

            return $operation->fresh();
        });
    }

    public function paginate(Bundle $bundle, BundleStockOperationFilterData $filters): CursorPaginator
    {
        $organizationId = currentOrganizationId();
        $query = BundleStockOperation::query()
            ->where('organization_id', $organizationId)
            ->where('bundle_id', $bundle->id)
            ->when($filters->type, fn ($query, $type) => $query->where('type', $type))
            ->when($filters->status, fn ($query, $status) => $query->where('status', $status));

        return stableCursorPaginate(
            $query,
            $filters,
            tieBreakerColumn: 'catalog_bundle_stock_operations.id',
        );
    }

    public function retrieve(Bundle $bundle, string $operationId): BundleStockOperation
    {
        $organizationId = currentOrganizationId();

        return BundleStockOperation::query()
            ->where('organization_id', $organizationId)
            ->where('bundle_id', $bundle->id)
            ->whereKey($operationId)
            ->firstOrFail();
    }

    /**
     * @return EloquentCollection<int, BundleItem>
     */
    private function lockBundleItems(Bundle $bundle): EloquentCollection
    {
        /** @var EloquentCollection<int, BundleItem> $items */
        $items = $bundle->items()
            ->with(['catalogItem.inventoryItem'])
            ->lockForUpdate()
            ->get();

        return $items;
    }

    private function lockBundleWithEvidence(Bundle $bundle, string $organizationId): Bundle
    {
        if ($bundle->organization_id !== $organizationId) {
            throw (new ModelNotFoundException)->setModel(Bundle::class, [$bundle->id]);
        }

        /** @var Bundle $lockedBundle */
        $lockedBundle = Bundle::query()
            ->where('organization_id', $organizationId)
            ->whereKey($bundle->id)
            ->lockForUpdate()
            ->firstOrFail();

        $lockedBundle->load('catalogItem.inventoryItem');
        $lockedBundle->setRelation('items', $this->lockBundleItems($lockedBundle));

        return $lockedBundle;
    }

    /**
     * The components whose stock is counted, the only ones an operation moves.
     *
     * @return Collection<string, BundleItem> keyed by inventory item id
     */
    private function trackedComponents(Bundle $bundle): Collection
    {
        return $bundle->items->toBase()
            ->filter(fn (BundleItem $bundleItem): bool => $bundleItem->catalogItem?->inventoryItem?->stock_tracking_enabled === true)
            ->keyBy(fn (BundleItem $bundleItem): string => $bundleItem->catalogItem->inventoryItem->id);
    }

    private function assertOperationState(Bundle $bundle, BundleStockOperationType $type): void
    {
        /** @var list<array{code: string, context: array<string, string>}> $errors */
        $errors = [];
        /** @var CatalogItem|null $catalogItem */
        $catalogItem = $bundle->catalogItem;
        /** @var InventoryItem|null $inventoryItem */
        $inventoryItem = $catalogItem?->inventoryItem;

        if (!$catalogItem instanceof CatalogItem || !$catalogItem->is_active) {
            $errors[] = [
                'code'    => 'bundle_inactive',
                'context' => ['bundle_id' => $bundle->id],
            ];
        }

        if (!$inventoryItem instanceof InventoryItem || !$inventoryItem->stock_tracking_enabled) {
            $errors[] = [
                'code'    => 'bundle_tracking_disabled',
                'context' => ['bundle_id' => $bundle->id],
            ];
        }

        foreach ($bundle->items as $bundleItem) {
            /** @var CatalogItem|null $component */
            $component = $bundleItem->catalogItem;

            if (!$component instanceof CatalogItem || !$component->is_active) {
                $errors[] = [
                    'code'    => 'component_inactive',
                    'context' => ['item_id' => $bundleItem->item_id],
                ];
            }
        }

        // it would come in without any cost; taking apart stays allowed, or the bundles would be stuck
        if ($type === BundleStockOperationType::Attach && $this->trackedComponents($bundle)->isEmpty()) {
            $errors[] = [
                'code'    => 'no_component_tracked',
                'context' => ['bundle_id' => $bundle->id],
            ];
        }

        if ($errors !== []) {
            throw BundleException::stockOperationInvalidState($errors);
        }
    }

    /**
     * @param  EloquentCollection<int, BundleItem>  $items
     * @param  Collection<int, BundleStockOperationComponentData>  $components
     */
    private function assertComponentsMatchComposition(
        EloquentCollection $items,
        Collection $components,
    ): void {
        $itemIds = $items->pluck('id')->sort()->values()->all();
        $componentIds = $components->pluck('bundleItemId')->sort()->values()->all();

        if ($itemIds !== $componentIds) {
            throw ValidationException::withMessages([
                'components' => __('catalog::validation.bundle_stock_operation_components_mismatch'),
            ]);
        }
    }

    private function validateOperationFields(Bundle $bundle, BundleStockOperationData $data): void
    {
        /** @var array<string, list<string>> $errors */
        $errors = [];
        $catalogItem = $bundle->catalogItem;
        $bundleInventory = $catalogItem->inventoryItem;
        $trackedById = $this->trackedComponents($bundle)->keyBy('id');
        // nothing is read of a component whose stock is not counted
        $components = $data->components->filter(fn (BundleStockOperationComponentData $component): bool => $trackedById->has($component->bundleItemId));

        if ($data->type === BundleStockOperationType::Attach) {
            if ($data->sourceStockIds !== []) {
                $this->addOperationFieldError(
                    $errors,
                    'stock_ids',
                    __('catalog::validation.bundle_stock_operation_stock_ids_prohibited'),
                );
            }

            $this->validateExpiration($data, $bundleInventory, '', $errors);

            foreach ($components as $component) {
                if ($component->expirationDate !== null || $component->expirationUnknown) {
                    $this->addOperationFieldError(
                        $errors,
                        "components.{$component->bundleItemId}.expiration_date",
                        __('catalog::validation.bundle_stock_operation_expiration_prohibited'),
                    );
                }

                /** @var BundleItem $bundleItem */
                $bundleItem = $trackedById->get($component->bundleItemId);
                $componentCatalogItem = $bundleItem->catalogItem;
                $componentInventory = $componentCatalogItem->inventoryItem;

                $this->validateStockIdsForDeductionStrategy(
                    $component->stockIds,
                    $componentInventory,
                    "components.{$component->bundleItemId}.stock_ids",
                    $errors,
                );
            }
        } else {
            if ($data->expirationDate !== null || $data->expirationUnknown) {
                $this->addOperationFieldError(
                    $errors,
                    'expiration_date',
                    __('catalog::validation.bundle_stock_operation_expiration_prohibited'),
                );
            }

            $this->validateStockIdsForDeductionStrategy(
                $data->sourceStockIds,
                $bundleInventory,
                'stock_ids',
                $errors,
            );

            foreach ($components as $component) {
                /** @var BundleItem $bundleItem */
                $bundleItem = $trackedById->get($component->bundleItemId);
                $componentCatalogItem = $bundleItem->catalogItem;
                $componentInventory = $componentCatalogItem->inventoryItem;

                if ($component->stockIds !== []) {
                    $this->addOperationFieldError(
                        $errors,
                        "components.{$component->bundleItemId}.stock_ids",
                        __('catalog::validation.bundle_stock_operation_stock_ids_prohibited'),
                    );
                }

                $this->validateExpiration($component, $componentInventory, "components.{$component->bundleItemId}.", $errors);
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * @param  list<string>  $stockIds
     * @param  array<string, list<string>>  $errors
     */
    private function validateStockIdsForDeductionStrategy(
        array $stockIds,
        InventoryItem $inventoryItem,
        string $path,
        array &$errors,
    ): void {
        if ($inventoryItem->deduction_strategy === DeductionStrategy::Manual && $stockIds === []) {
            $this->addOperationFieldError(
                $errors,
                $path,
                __('catalog::validation.bundle_stock_operation_manual_stock_ids_required'),
            );
        }

        if ($inventoryItem->deduction_strategy !== DeductionStrategy::Manual && $stockIds !== []) {
            $this->addOperationFieldError(
                $errors,
                $path,
                __('catalog::validation.bundle_stock_operation_stock_ids_strategy_prohibited'),
            );
        }
    }

    /**
     * @param  array<string, list<string>>  $errors
     */
    private function addOperationFieldError(array &$errors, string $path, string $message): void
    {
        $errors[$path][] = $message;
    }

    /**
     * @param  array<string, list<string>>  $errors
     */
    private function validateExpiration(
        BundleStockOperationData|BundleStockOperationComponentData $lot,
        InventoryItem $inventoryItem,
        string $pathPrefix,
        array &$errors,
    ): void {
        foreach (LotExpirationRules::errors($inventoryItem, $lot->expirationDate !== null, $lot->expirationUnknown) as $field => $message) {
            $this->addOperationFieldError($errors, $pathPrefix.$field, $message);
        }
    }

    /**
     * @return array{snapshot: array<int, array<string, mixed>>, stockLocation: StockLocation}
     */
    private function validateAndPrepareOperation(
        Bundle $bundle,
        BundleStockOperationData $data,
        ?BundleStockOperation $operation = null,
    ): array {
        $snapshot = $this->compositionSnapshot($bundle->items);

        if ($operation !== null && $snapshot != $operation->composition_snapshot) {
            throw BundleException::stockOperationCompositionChanged($operation->id);
        }

        $this->assertOperationState($bundle, $data->type);
        $this->assertComponentsMatchComposition($bundle->items, $data->components);
        $this->validateOperationFields($bundle, $data);

        return [
            'snapshot'      => $snapshot,
            'stockLocation' => $this->resolveStockLocation($data->locationId),
        ];
    }

    private function resolveStockLocation(string $stockLocationId): StockLocation
    {
        /** @var StockLocation $stockLocation */
        $stockLocation = StockLocation::query()
            ->where('organization_id', currentOrganizationId())
            ->whereKey($stockLocationId)
            ->lockForUpdate()
            ->firstOrFail();

        $stockLocation->load('inventoryLocation');
        if (!$stockLocation->inventoryLocation instanceof InventoryLocation) {
            throw (new ModelNotFoundException)->setModel(InventoryLocation::class, [$stockLocationId]);
        }

        if (!$stockLocation->inventoryLocation->is_active) {
            throw BundleException::stockOperationInvalidState([[
                'code'    => 'stock_location_inactive',
                'context' => ['location_id' => $stockLocationId],
            ]]);
        }

        return $stockLocation;
    }

    private function recordOutgoingTransaction(
        Bundle $bundle,
        BundleStockOperation $operation,
        BundleStockOperationData $data,
        string $inventoryLocationId,
    ): InventoryTransaction {
        $movements = [];
        $componentsByBundleItemId = $data->components->keyBy('bundleItemId');

        if ($data->type === BundleStockOperationType::Attach) {
            foreach ($this->trackedComponents($bundle) as $bundleItem) {
                $inventoryItem = $bundleItem->catalogItem->inventoryItem;
                /** @var BundleStockOperationComponentData $component */
                $component = $componentsByBundleItemId->get($bundleItem->id);

                $movements[] = [
                    'item_id'     => $inventoryItem->id,
                    'location_id' => $inventoryLocationId,
                    'type'        => MovementType::Out,
                    'quantity'    => (string) ($data->quantity * $bundleItem->quantity),
                    'unit_code'   => $inventoryItem->base_unit_code,
                    'stock_ids'   => $component->stockIds,
                    'strategy'    => $inventoryItem->deduction_strategy?->value,
                ];
            }
        } else {
            $catalogItem = $bundle->catalogItem;
            $inventoryItem = $catalogItem->inventoryItem;

            $movements[] = [
                'item_id'     => $inventoryItem->id,
                'location_id' => $inventoryLocationId,
                'type'        => MovementType::Out,
                'quantity'    => (string) $data->quantity,
                'unit_code'   => $inventoryItem->base_unit_code,
                'stock_ids'   => $data->sourceStockIds,
                'strategy'    => $inventoryItem->deduction_strategy?->value,
            ];
        }

        return $this->inventoryInterface->recordTransaction([
            'idempotency_key'  => "{$operation->id}:out",
            'reference_type'   => $operation->getMorphClass(),
            'reference_id'     => $operation->id,
            'transaction_type' => TransactionType::Out,
            'movements'        => $movements,
            'metadata'         => ['bundle_stock_operation_id' => $operation->id],
        ], ['movements']);
    }

    /**
     * @param  Collection<int, InventoryMovement>  $outMovements
     * @return InventoryTransaction|null null when bundles are taken apart and no component is tracked
     */
    private function recordIncomingTransaction(
        Bundle $bundle,
        BundleStockOperation $operation,
        BundleStockOperationData $data,
        string $inventoryLocationId,
        Collection $outMovements,
    ): ?InventoryTransaction {
        $currencyCodes = $outMovements->pluck('currency_code')->filter()->unique();

        if ($currencyCodes->count() !== 1) {
            throw BundleException::stockOperationCurrencyMismatch();
        }

        $currencyCode = $currencyCodes->first();
        $movements = $data->type === BundleStockOperationType::Attach
            ? [$this->assembledMovement($bundle, $data, $outMovements)]
            : $this->componentMovements($bundle, $data, $this->componentCosts($bundle, $outMovements, $inventoryLocationId, $currencyCode));

        if ($movements === []) {
            return null;
        }

        return $this->inventoryInterface->recordTransaction([
            'idempotency_key'  => "{$operation->id}:in",
            'reference_type'   => $operation->getMorphClass(),
            'reference_id'     => $operation->id,
            'transaction_type' => TransactionType::In,
            'movements'        => array_map(fn (array $movement): array => $movement + [
                'location_id'   => $inventoryLocationId,
                'type'          => MovementType::In,
                'total_cost'    => $this->masterInterface->fromMinor((string) CostBreakdown::cost($movement['cost_breakdown']), $currencyCode),
                'currency_code' => $currencyCode,
            ], $movements),
            'metadata' => ['bundle_stock_operation_id' => $operation->id],
        ], ['movements']);
    }

    /**
     * The bundles assembled, their cost made of what each tracked component left its lots with.
     *
     * @param  Collection<int, InventoryMovement>  $outMovements
     * @return array<string, mixed>
     */
    private function assembledMovement(Bundle $bundle, BundleStockOperationData $data, Collection $outMovements): array
    {
        $inventoryItem = $bundle->catalogItem->inventoryItem;
        $partsByItem = $outMovements->groupBy('item_id')->map(fn (Collection $movements): array => $movements->pluck('cost_breakdown')->collapse()->all());

        return [
            'item_id'        => $inventoryItem->id,
            'quantity'       => (string) $data->quantity,
            'unit_code'      => $inventoryItem->base_unit_code,
            'cost_breakdown' => $this->trackedComponents($bundle)
                ->intersectByKeys($partsByItem)
                ->map(fn (BundleItem $bundleItem, string $itemId): array => [
                    'item_id'  => $itemId,
                    'quantity' => $bundleItem->quantity,
                    'parts'    => CostBreakdown::merge($partsByItem->get($itemId)),
                ])
                ->values()
                ->all(),
            'expiration_date'    => $data->expirationDate?->toDateString(),
            'expiration_unknown' => $data->expirationUnknown,
        ];
    }

    /**
     * The tracked components coming back from the bundles taken apart.
     *
     * @param  array<string, list<array<string, mixed>>>  $costs  keyed by inventory item id
     * @return list<array<string, mixed>>
     */
    private function componentMovements(Bundle $bundle, BundleStockOperationData $data, array $costs): array
    {
        $componentsByBundleItemId = $data->components->keyBy('bundleItemId');

        return $this->trackedComponents($bundle)
            ->map(function (BundleItem $bundleItem, string $itemId) use ($data, $costs, $componentsByBundleItemId): array {
                /** @var BundleStockOperationComponentData $component */
                $component = $componentsByBundleItemId->get($bundleItem->id);

                return [
                    'item_id'            => $itemId,
                    'quantity'           => (string) ($data->quantity * $bundleItem->quantity),
                    'unit_code'          => $bundleItem->catalogItem->inventoryItem->base_unit_code,
                    'cost_breakdown'     => $costs[$itemId],
                    'expiration_date'    => $component->expirationDate?->toDateString(),
                    'expiration_unknown' => $component->expirationUnknown,
                ];
            })
            ->values()
            ->all();
    }

    /**
     * What each tracked component comes back at, from the lots of the bundles taken apart. The cost a
     * lot kept for a component no longer tracked is left out: it leaves the stock with the bundle.
     *
     * @param  Collection<int, InventoryMovement>  $outMovements
     * @return array<string, list<array<string, mixed>>> keyed by inventory item id
     */
    private function componentCosts(Bundle $bundle, Collection $outMovements, string $inventoryLocationId, string $currencyCode): array
    {
        $components = $this->trackedComponents($bundle);
        // each lot taken: how many bundles, the cost it keeps by component, and the cost it does not
        $lots = $outMovements->toBase()->map(function (InventoryMovement $movement): array {
            [$kept, $unsplit] = collect($movement->cost_breakdown)->partition(fn (array $part): bool => isset($part['parts']));

            return [
                'bundles' => $movement->quantity,
                'kept'    => $kept->pluck('parts', 'item_id')->all(),
                'unsplit' => $unsplit->values()->all(),
            ];
        });

        // 1. what the lots kept for the component at the assembly
        $kept = $components->map(fn (BundleItem $component, string $itemId): array => $lots
            ->flatMap(fn (array $lot): array => $lot['kept'][$itemId] ?? [])
            ->all());

        // 2. its average cost here, for the bundles assembled before it was tracked
        $trackedSince = $components->map(fn (BundleItem $component, string $itemId): int => $component->quantity * $lots
            ->filter(fn (array $lot): bool => $lot['kept'] !== [] && !isset($lot['kept'][$itemId]))
            ->sum('bundles'));
        $averages = array_map(
            CostBreakdown::base(...),
            $this->inventoryInterface->averageCosts($inventoryLocationId, $currencyCode, $trackedSince->filter()->all()),
        );

        // 3. its share of a cost no lot keeps by component, for bundles found by a count
        $unsplitLots = $lots->filter(fn (array $lot): bool => $lot['unsplit'] !== []);
        $counted = $components->map(fn (BundleItem $component): int => $component->quantity * $unsplitLots->sum('bundles'));
        $shares = $this->shareByWorth(
            CostBreakdown::merge($unsplitLots->pluck('unsplit')->collapse()->all()),
            $this->inventoryInterface->averageCosts($inventoryLocationId, $currencyCode, $counted->filter()->all()),
        );

        return $kept
            ->map(fn (array $parts, string $itemId): array => [...$parts, ...$averages[$itemId] ?? [], ...$shares[$itemId] ?? []])
            ->map(fn (array $parts): array => $parts === [] ? CostBreakdown::base(0) : CostBreakdown::merge($parts))
            ->all();
    }

    /**
     * Shares parts between items by what each one is worth, equally when none is worth anything.
     *
     * @param  list<array<string, mixed>>  $parts
     * @param  array<string, int>  $worth  keyed by item id
     * @return array<string, array<array-key, array<string, mixed>>> keyed by item id, without the items worth nothing beside others
     */
    private function shareByWorth(array $parts, array $worth): array
    {
        $weights = array_filter($worth) ?: array_map(fn (): int => 1, $worth);
        $held = array_sum($weights);
        $taken = 0;
        $shares = [];

        foreach ($weights as $itemId => $weight) {
            $shares[$itemId] = ProportionalSplit::pieces($parts, held: $held, taken: $taken, taking: $weight);
            $taken += $weight;
        }

        return $shares;
    }

    /**
     * @param  EloquentCollection<int, BundleItem>  $items
     * @return array<int, array<string, mixed>>
     */
    private function compositionSnapshot(EloquentCollection $items): array
    {
        return $items->sortBy('id')->values()->map(fn (BundleItem $item): array => [
            'id'                => $item->id,
            'item_type'         => $item->item_type,
            'item_id'           => $item->item_id,
            'quantity'          => $item->quantity,
            'display_unit_code' => $item->display_unit_code,
        ])->values()->all();
    }
}
