<?php

declare(strict_types=1);

namespace Lahatre\Inventory\Services;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Lahatre\Inventory\Contracts\HasInventoryItem;
use Lahatre\Inventory\Contracts\HasInventoryLocation;
use Lahatre\Inventory\Contracts\InventoryInterface;
use Lahatre\Inventory\Data\InventoryItemConfigurationData;
use Lahatre\Inventory\Data\InventoryLocationConfigurationData;
use Lahatre\Inventory\Data\MovementData;
use Lahatre\Inventory\Data\MovementExecutionContextData;
use Lahatre\Inventory\Data\TransactionData;
use Lahatre\Inventory\Enums\DeductionStrategy;
use Lahatre\Inventory\Enums\MovementType;
use Lahatre\Inventory\Enums\TransactionType;
use Lahatre\Inventory\Exceptions\AdjustmentAverageCostUnavailableException;
use Lahatre\Inventory\Exceptions\AdjustmentBelowBlockedException;
use Lahatre\Inventory\Exceptions\AdjustmentNoOpException;
use Lahatre\Inventory\Exceptions\AdjustmentStockChangedException;
use Lahatre\Inventory\Exceptions\IdempotencyKeyReuseException;
use Lahatre\Inventory\Exceptions\InboundCostRequiredException;
use Lahatre\Inventory\Exceptions\InsufficientStockException;
use Lahatre\Inventory\Exceptions\PreviewRollbackException;
use Lahatre\Inventory\Exceptions\ReversalException;
use Lahatre\Inventory\Models\InventoryItem;
use Lahatre\Inventory\Models\InventoryLocation;
use Lahatre\Inventory\Models\InventoryMovement;
use Lahatre\Inventory\Models\InventoryStock;
use Lahatre\Inventory\Models\InventoryStockBlock;
use Lahatre\Inventory\Models\InventoryTransaction;
use Lahatre\Inventory\Services\Item\ManageInventoryItemService;
use Lahatre\Inventory\Services\Location\ManageInventoryLocationService;
use Lahatre\Inventory\Validation\LotExpirationRules;
use Lahatre\Inventory\Validation\TransactionValidator;
use Lahatre\Master\Contracts\MasterInterface;
use Lahatre\Organization\Contracts\OrganizationInterface;
use Lahatre\Organization\Enums\ExchangeRateContext;
use Lahatre\Organization\Exceptions\OrganizationException;
use Lahatre\Shared\Support\Decimal;
use Lahatre\Shared\Support\ProportionalSplit;
use Lahatre\Shared\Support\TransactionLock;

class InventoryService implements InventoryInterface
{
    /**
     * @var array<string, Collection<int, InventoryStock>>
     */
    protected array $stockSelectionCache = [];

    /**
     * @var array<string, Collection<int, InventoryStockBlock>>
     */
    protected array $blockSelectionCache = [];

    /**
     * The lots locked by the transaction being recorded, one instance each, so every movement
     * touching a lot sees what the movements before it changed.
     *
     * @var array<string, InventoryStock>
     */
    protected array $lockedStocks = [];

    /**
     * Blocks touched by the transaction being recorded, one instance each, as for the lots.
     *
     * @var array<string, InventoryStockBlock>
     */
    protected array $lockedBlocks = [];

    public function __construct(
        protected MasterInterface $masterInterface,
        protected TransactionValidator $transactionValidator,
        protected ManageInventoryItemService $inventoryItemService,
        protected ManageInventoryLocationService $inventoryLocationService,
        protected TransactionPayloadHasher $transactionPayloadHasher,
        protected TransactionErrorKeyMapper $transactionErrorKeyMapper,
        protected OrganizationInterface $organizationInterface,
    ) {}

    public function createLocation(HasInventoryLocation $model, ?InventoryLocationConfigurationData $configuration = null): InventoryLocation
    {
        return $this->inventoryLocationService->create($model, $configuration);
    }

    /**
     * @param  array<int, HasInventoryLocation>|Collection<int, HasInventoryLocation>  $models
     * @param  array<string, InventoryLocationConfigurationData>|Collection<string, InventoryLocationConfigurationData>  $configurations
     */
    public function createManyLocations(array|Collection $models, array|Collection $configurations = []): Collection
    {
        return $this->inventoryLocationService->createMany($models, $configurations);
    }

    public function createItem(HasInventoryItem $model, ?InventoryItemConfigurationData $configuration = null): InventoryItem
    {
        return $this->inventoryItemService->create($model, $configuration);
    }

    /**
     * @param  array<int, HasInventoryItem>|Collection<int, HasInventoryItem>  $models
     */
    public function createManyItems(array|Collection $models, array|Collection $configurations = []): Collection
    {
        return $this->inventoryItemService->createMany($models, $configurations);
    }

    public function updateLocation(HasInventoryLocation $model, array $data): InventoryLocation
    {
        return $this->inventoryLocationService->update($model, $data);
    }

    public function updateItem(HasInventoryItem $model, array $data): InventoryItem
    {
        return $this->inventoryItemService->update($model, $data);
    }

    public function deleteLocation(HasInventoryLocation $model): void
    {
        $this->inventoryLocationService->delete($model);
    }

    public function deleteItem(HasInventoryItem $model): void
    {
        $this->inventoryItemService->delete($model);
    }

    /**
     * @param  array<int, HasInventoryItem>|Collection<int, HasInventoryItem>  $models
     */
    public function deleteManyItems(array|Collection $models): void
    {
        $this->inventoryItemService->deleteMany($models);
    }

    /**
     * @param  array<int|string, mixed>  $with
     */
    public function recordTransaction(array $data, array $with = ['movements'], ?array $errorKeyMap = null): InventoryTransaction
    {
        $this->transactionErrorKeyMapper->validate($errorKeyMap);

        try {
            return DB::transaction(fn (): InventoryTransaction => $this->recordTransactionInternal(
                data: $data,
                with: $with,
            ));
        } catch (ValidationException $exception) {
            throw $this->transactionErrorKeyMapper->mapValidationException($exception, $errorKeyMap);
        }
    }

    public function previewTransaction(array $data, ?array $errorKeyMap = null): void
    {
        $this->transactionErrorKeyMapper->validate($errorKeyMap);

        try {
            $this->runPreview(function () use ($data): void {
                $this->recordTransactionInternal(
                    data: $data,
                    with: [],
                    preview: true,
                );
            });
        } catch (ValidationException $exception) {
            throw $this->transactionErrorKeyMapper->mapValidationException($exception, $errorKeyMap);
        }
    }

    public function reverseTransaction(string $originalTransactionId, ?array $metadata = null, array $with = ['movements'], ?array $errorKeyMap = null): InventoryTransaction
    {
        $this->transactionErrorKeyMapper->validate($errorKeyMap);
        try {
            return DB::transaction(function () use ($originalTransactionId, $metadata, $with): InventoryTransaction {
                $original = $this->loadTransactionForReversal(
                    originalTransactionId: $originalTransactionId,
                    organizationId: currentOrganizationId(),
                );

                $payload = $this->buildReversalPayload($original, $metadata);

                if ($original->reversal !== null) {
                    if ($original->reversal->idempotency_key !== $payload['idempotency_key']) {
                        throw ReversalException::alreadyReversed($original->id);
                    }

                    return $this->recordTransactionInternal(
                        data: $payload,
                        with: $with,
                        costsInMinor: true,
                        allowLegacyExpiration: true,
                        resolveConversions: false,
                    );
                }

                $this->assertReversalItemsTrackStock($original);

                return $this->recordTransactionInternal(
                    data: $payload,
                    with: $with,
                    reversalOfTransactionId: $original->id,
                    costsInMinor: true,
                    allowLegacyExpiration: true,
                    resolveConversions: false,
                );
            });
        } catch (ValidationException $exception) {
            throw $this->transactionErrorKeyMapper->mapValidationException($exception, $errorKeyMap);
        }
    }

    public function previewReversal(string $originalTransactionId, ?array $metadata = null, ?array $errorKeyMap = null): void
    {
        $this->transactionErrorKeyMapper->validate($errorKeyMap);
        try {
            $this->runPreview(function () use ($originalTransactionId, $metadata): void {
                $original = $this->loadTransactionForReversal(
                    originalTransactionId: $originalTransactionId,
                    organizationId: currentOrganizationId(),
                );

                if ($original->reversal !== null) {
                    throw ReversalException::alreadyReversed($original->id);
                }

                $this->assertReversalItemsTrackStock($original);

                $this->recordTransactionInternal(
                    data: $this->buildReversalPayload($original, $metadata),
                    with: [],
                    reversalOfTransactionId: $original->id,
                    costsInMinor: true,
                    preview: true,
                    allowLegacyExpiration: true,
                    resolveConversions: false,
                );
            });
        } catch (ValidationException $exception) {
            throw $this->transactionErrorKeyMapper->mapValidationException($exception, $errorKeyMap);
        }
    }

    public function movementsOf(array $transactionIds): Collection
    {
        return InventoryMovement::query()
            ->where('organization_id', currentOrganizationId())
            ->whereIn('transaction_id', $transactionIds)
            ->with(['stock', 'item'])
            ->orderBy('id')
            ->get();
    }

    public function blockedQuantities(string $referenceType, string $referenceId, array $stockIds): Collection
    {
        return InventoryStockBlock::query()
            ->where('organization_id', currentOrganizationId())
            ->where('reference_type', $referenceType)
            ->where('reference_id', $referenceId)
            ->whereIn('stock_id', $stockIds)
            ->pluck('quantity', 'stock_id');
    }

    public function averageCosts(string $locationId, string $currencyCode, array $quantities): array
    {
        if ($quantities === []) {
            return [];
        }

        $onHand = InventoryStock::query()
            ->where('organization_id', currentOrganizationId())
            ->where('location_id', $locationId)
            ->whereIn('item_id', array_keys($quantities))
            ->where('currency_code', $currencyCode)
            ->where('on_hand', '>', 0)
            ->groupBy('item_id')
            ->selectRaw('item_id, SUM(on_hand) AS quantity, SUM(on_hand_cost) AS cost')
            ->toBase()
            ->get()
            ->keyBy('item_id');

        return collect($quantities)
            ->map(function (int $quantity, string $itemId) use ($onHand): int {
                $lots = $onHand->get($itemId);

                return $lots === null ? 0 : (int) bcdiv(bcmul((string) $lots->cost, (string) $quantity, 0), (string) $lots->quantity, 0);
            })
            ->all();
    }

    public function lockOnHand(array $itemIdsByLocation): array
    {
        if ($itemIdsByLocation === []) {
            return [];
        }

        $this->holdAdjustments(array_keys($itemIdsByLocation));

        $stocks = InventoryStock::query()
            ->where('organization_id', currentOrganizationId())
            ->where('on_hand', '>', 0)
            ->where(function (Builder $query) use ($itemIdsByLocation): void {
                foreach ($itemIdsByLocation as $locationId => $itemIds) {
                    $query->orWhere(fn (Builder $query): Builder => $query->where('location_id', $locationId)->whereIn('item_id', $itemIds));
                }
            })
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['location_id', 'item_id', 'on_hand']);

        $onHand = [];
        foreach ($stocks as $stock) {
            $onHand[$stock->location_id][$stock->item_id] = ($onHand[$stock->location_id][$stock->item_id] ?? 0) + $stock->on_hand;
        }

        return $onHand;
    }

    /**
     * Adjustments of a location wait for each other. Locking its lots is not enough: goods found
     * enter as a new lot, which an adjustment already waiting for the others would not see.
     *
     * @param  list<string>  $locationIds
     */
    protected function holdAdjustments(array $locationIds): void
    {
        TransactionLock::acquire(...array_map(fn (string $locationId): string => "inventory.adjustment:{$locationId}", $locationIds));
    }

    /**
     * @param  Closure(): void  $operation
     */
    protected function runPreview(Closure $operation): void
    {
        try {
            DB::transaction(function () use ($operation): void {
                Model::withoutEvents(function () use ($operation): void {
                    $operation();

                    throw new PreviewRollbackException;
                });
            });
        } catch (PreviewRollbackException) {
            return;
        }
    }

    protected function loadTransactionForReversal(
        string $originalTransactionId,
        string $organizationId,
    ): InventoryTransaction {
        $original = InventoryTransaction::query()
            ->where('organization_id', $organizationId)
            ->whereKey($originalTransactionId)
            ->with([
                'movements.stock' => fn ($query) => $query->withTrashed(),
                'reversal',
            ])
            ->lockForUpdate()
            ->first();

        if (!$original) {
            throw ReversalException::transactionNotFound($originalTransactionId);
        }

        if ($original->reversal_of_transaction_id !== null) {
            throw ReversalException::cannotReverseReversal($original->id);
        }

        return $original;
    }

    protected function assertReversalItemsTrackStock(InventoryTransaction $transaction): void
    {
        $itemIds = $transaction->movements->pluck('item_id')->unique()->values();

        $disabledItemId = InventoryItem::query()
            ->where('organization_id', currentOrganizationId())
            ->whereIn('id', $itemIds)
            ->where('stock_tracking_enabled', false)
            ->value('id');

        if (is_string($disabledItemId)) {
            throw ReversalException::itemTrackingDisabled($disabledItemId);
        }
    }

    protected function recordTransactionInternal(
        array $data,
        array $with = ['movements'],
        ?string $reversalOfTransactionId = null,
        bool $costsInMinor = false,
        bool $preview = false,
        bool $allowLegacyExpiration = false,
        bool $resolveConversions = true,
    ): InventoryTransaction {
        $organizationId = currentOrganizationId();

        $this->stockSelectionCache = [];
        $this->blockSelectionCache = [];
        $this->lockedStocks = [];
        $this->lockedBlocks = [];
        $transferReversalBatches = $data['_transfer_reversal_batches'] ?? null;
        $reblockedMovements = $data['_reblocked_movements'] ?? [];
        $resolvedData = $this->resolveTransactionReferences($data);
        [$validatedData, $lookups] = $this->transactionValidator->validate($resolvedData, $allowLegacyExpiration);
        if ($preview) {
            $validatedData['idempotency_key'] = 'preview-'.Str::uuid()->toString();
        }

        /** @var Collection<string, InventoryItem> $items */
        $items = $lookups['items'];
        $transaction = TransactionData::fromArray($validatedData, $this->masterInterface, $costsInMinor);
        $this->assertBreakdownsAddUp($transaction);
        $payloadHash = $this->transactionPayloadHasher->hash($transaction);

        $tx = InventoryTransaction::query()->firstOrCreate(
            [
                'organization_id' => $organizationId,
                'idempotency_key' => $transaction->idempotencyKey,
            ],
            [
                'payload_hash'               => $payloadHash,
                'reference_type'             => $transaction->referenceType,
                'reference_id'               => $transaction->referenceId,
                'transaction_type'           => $transaction->transactionType,
                'metadata'                   => $transaction->metadata,
                'reversal_of_transaction_id' => $reversalOfTransactionId,
            ]
        );

        if (!$tx->wasRecentlyCreated) {
            if ($tx->payload_hash !== $payloadHash) {
                throw new IdempotencyKeyReuseException($transaction->idempotencyKey);
            }

            return $tx->load($with);
        }

        if ($resolveConversions) {
            $transaction = $this->resolveInboundConversions($transaction);
        }

        $movementContexts = $this->buildMovementContexts($transaction, $items);

        match ($transaction->transactionType) {
            TransactionType::In       => $this->processInMovements($tx, $movementContexts, $reblockedMovements),
            TransactionType::Out      => $this->processOutMovements($tx, $movementContexts),
            TransactionType::Block    => $this->processBlockMovements($tx, $movementContexts),
            TransactionType::Release  => $this->processReleaseMovements($tx, $movementContexts),
            TransactionType::Transfer => $transferReversalBatches === null
                ? $this->processTransferMovements($tx, $movementContexts)
                : $this->processTransferReversalMovements($tx, $transferReversalBatches, $movementContexts),
            TransactionType::Adjustment => $this->processAdjustmentMovements($tx, $movementContexts),
        };

        return $tx->load($with);
    }

    /** @throws ValidationException If the parts an entry says its cost is made of do not add up to it. */
    protected function assertBreakdownsAddUp(TransactionData $transaction): void
    {
        $errors = [];
        foreach ($transaction->movements as $index => $movement) {
            $parts = $movement->costBreakdown === null ? null : CostBreakdown::cost($movement->costBreakdown);

            if ($parts !== null && $parts !== $movement->totalCost) {
                $errors["movements.{$index}.cost_breakdown"] = [__('inventory::validation.cost_breakdown_mismatch', ['parts' => $parts, 'total' => $movement->totalCost])];
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /** Only an entry and an adjustment bring a cost. */
    protected function resolveInboundConversions(TransactionData $transaction): TransactionData
    {
        if (!in_array($transaction->transactionType, [TransactionType::In, TransactionType::Adjustment], true)) {
            return $transaction;
        }

        $errors = [];
        // one instant for the whole entry, so that every amount takes the same rate
        $at = CarbonImmutable::now();
        $movements = $transaction->movements->map(
            function (MovementData $movement, int $index) use (&$errors, $at): MovementData {
                if ($movement->totalCost === null || $movement->currencyCode === null) {
                    return $movement;
                }

                $convert = fn (int $amount): array => $this->organizationInterface->resolveMinorConversion(
                    amountMinor: (string) $amount,
                    transactionCurrencyCode: $movement->currencyCode,
                    context: ExchangeRateContext::Default,
                    at: $at,
                );

                try {
                    $conversion = $convert($movement->totalCost);
                } catch (OrganizationException $exception) {
                    $errors["movements.{$index}.currency_code"] = [$exception->getMessage()];

                    return $movement;
                }

                $convertedCost = (int) $conversion['amount_in_functional_currency'];

                return $movement->withConvertedCost(
                    totalCost: $convertedCost,
                    currencyCode: $conversion['functional_currency_code'],
                    exchangeMetadata: $conversion,
                    costBreakdown: $movement->costBreakdown === null ? null : CostBreakdown::convert(
                        $movement->costBreakdown,
                        $movement->totalCost,
                        $convertedCost,
                        fn (int $amount): int => (int) $convert($amount)['amount_in_functional_currency'],
                    ),
                );
            }
        );

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $transaction->withMovements($movements);
    }

    protected function buildReversalPayload(InventoryTransaction $original, ?array $metadata): array
    {
        if ($original->transaction_type === TransactionType::Transfer) {
            return $this->buildTransferReversalPayload($original, $metadata);
        }

        $transactionType = match ($original->transaction_type) {
            TransactionType::In      => TransactionType::Out,
            TransactionType::Out     => TransactionType::In,
            TransactionType::Block   => TransactionType::Release,
            TransactionType::Release => TransactionType::Block,
            default                  => throw ReversalException::typeNotSupported($original->id, $original->transaction_type->value),
        };

        $movements = $original->movements->map(function (InventoryMovement $movement) use ($original): array {
            if ($original->transaction_type === TransactionType::Block || $original->transaction_type === TransactionType::Release) {
                return [
                    'item_id'     => $movement->item_id,
                    'location_id' => $movement->location_id,
                    'quantity'    => $movement->quantity,
                    'unit_code'   => $movement->base_unit_code,
                    'strategy'    => DeductionStrategy::Manual->value,
                    'stock_ids'   => [$movement->stock_id],
                    'metadata'    => $movement->metadata,
                ];
            }

            if ($original->transaction_type === TransactionType::In) {
                return [
                    'item_id'           => $movement->item_id,
                    'location_id'       => $movement->location_id,
                    'type'              => MovementType::Out->value,
                    'quantity'          => $movement->quantity,
                    'unit_code'         => $movement->base_unit_code,
                    'strategy'          => DeductionStrategy::Manual->value,
                    'stock_ids'         => [$movement->stock_id],
                    'metadata'          => $movement->metadata,
                    'exchange_metadata' => $movement->exchange_metadata,
                ];
            }

            // the date is the lot's, which may have been corrected since the goods left
            return [
                'item_id'           => $movement->item_id,
                'location_id'       => $movement->location_id,
                'type'              => MovementType::In->value,
                'quantity'          => $movement->quantity,
                'unit_code'         => $movement->base_unit_code,
                'total_cost'        => $movement->total_cost,
                'cost_breakdown'    => $movement->cost_breakdown,
                'currency_code'     => $movement->currency_code,
                'expiration_date'   => $movement->stock->expiration_date,
                'metadata'          => $movement->metadata,
                'stock_metadata'    => $movement->stock_metadata_snapshot,
                'exchange_metadata' => $movement->exchange_metadata,
            ];
        })->values()->all();

        return [
            'idempotency_key'      => $original->id.':reverse',
            'reference_type'       => $original->reference_type,
            'reference_id'         => $original->reference_id,
            'transaction_type'     => $transactionType->value,
            'metadata'             => $metadata,
            'movements'            => $movements,
            '_reblocked_movements' => $original->movements->values()
                ->filter(fn (InventoryMovement $movement): bool => $movement->is_from_blocked)
                ->keys()->all(),
        ];
    }

    protected function buildTransferReversalPayload(InventoryTransaction $original, ?array $metadata): array
    {
        $groups = $original->movements->groupBy('link_id');
        if ($groups->has('')) {
            throw ReversalException::inconsistentMovement($original->movements->first()->id);
        }

        $movements = [];
        $batches = [];

        foreach ($groups as $linkId => $group) {
            $outbound = $group->where('movement_type', MovementType::Out);
            $inbound = $group->where('movement_type', MovementType::In);

            if ($outbound->isEmpty() || $inbound->isEmpty()) {
                throw ReversalException::inconsistentMovement($group->first()->id);
            }

            $sourceId = $outbound->pluck('location_id')->unique();
            $destinationId = $inbound->pluck('location_id')->unique();
            $itemIds = $group->pluck('item_id')->unique();

            if ($sourceId->count() !== 1 || $destinationId->count() !== 1 || $itemIds->count() !== 1) {
                throw ReversalException::inconsistentMovement($group->first()->id);
            }

            $movements[] = [
                'item_id'        => $itemIds->first(),
                'location_id'    => $destinationId->first(),
                'to_location_id' => $sourceId->first(),
                'quantity'       => (string) $inbound->sum('quantity'),
                'unit_code'      => $inbound->first()->base_unit_code,
                'strategy'       => DeductionStrategy::Manual->value,
                'stock_ids'      => $inbound->pluck('stock_id')->unique()->values()->all(),
            ];

            $batches[] = [
                'link_id'  => $linkId,
                'outbound' => $inbound->map(fn (InventoryMovement $movement): array => [
                    'movement_id'       => $movement->id,
                    'stock_id'          => $movement->stock_id,
                    'item_id'           => $movement->item_id,
                    'location_id'       => $movement->location_id,
                    'quantity'          => $movement->quantity,
                    'base_unit_code'    => $movement->base_unit_code,
                    'currency_code'     => $movement->currency_code,
                    'metadata'          => $movement->metadata,
                    'exchange_metadata' => $movement->exchange_metadata,
                ])->values()->all(),
                'inbound' => $outbound->map(fn (InventoryMovement $movement): array => [
                    'movement_id'       => $movement->id,
                    'item_id'           => $movement->item_id,
                    'location_id'       => $movement->location_id,
                    'quantity'          => $movement->quantity,
                    'base_unit_code'    => $movement->base_unit_code,
                    'total_cost'        => $movement->total_cost,
                    'cost_breakdown'    => $movement->cost_breakdown,
                    'currency_code'     => $movement->currency_code,
                    'expiration_date'   => $movement->stock->expiration_date,
                    'metadata'          => $movement->metadata,
                    'stock_metadata'    => $movement->stock_metadata_snapshot,
                    'exchange_metadata' => $movement->exchange_metadata,
                ])->values()->all(),
            ];
        }

        return [
            'idempotency_key'            => $original->id.':reverse',
            'reference_type'             => $original->reference_type,
            'reference_id'               => $original->reference_id,
            'transaction_type'           => TransactionType::Transfer->value,
            'metadata'                   => $metadata,
            'movements'                  => $movements,
            '_transfer_reversal_batches' => $batches,
        ];
    }

    /**
     * Normalizes optional external item and location model references into internal inventory IDs
     * before transaction validation and ledger persistence.
     *
     * When enabled, missing inventory records are ensured through the dedicated management services.
     */
    protected function resolveTransactionReferences(array $data): array
    {
        if (!(bool) config('inventory.enable_model_reference_preprocessing', false)) {
            return $data;
        }

        $movements = collect($data['movements'] ?? []);

        $resolvedItems = $this->inventoryItemService->ensure(
            $movements
                ->map(fn (mixed $movement): mixed => is_array($movement) ? ($movement['item'] ?? $movement['item_id'] ?? null) : null)
                ->filter(fn (mixed $reference): bool => $reference instanceof HasInventoryItem)
                ->values()
        )->keyBy(fn (InventoryItem $item): string => $item->itemable_type.':'.$item->itemable_id);

        $resolvedLocations = $this->inventoryLocationService->ensure(
            $movements
                ->flatMap(function (mixed $movement): array {
                    if (!is_array($movement)) {
                        return [];
                    }

                    return [
                        $movement['location'] ?? $movement['location_id'] ?? null,
                        $movement['to_location'] ?? $movement['to_location_id'] ?? null,
                    ];
                })
                ->filter(fn (mixed $reference): bool => $reference instanceof HasInventoryLocation)
                ->values()
        )->keyBy(fn (InventoryLocation $location): string => $location->external_type.':'.$location->external_id);

        $data['movements'] = $movements->map(function (mixed $movement) use ($resolvedItems, $resolvedLocations): mixed {
            if (!is_array($movement)) {
                return $movement;
            }

            $itemReference = $movement['item'] ?? $movement['item_id'] ?? null;
            if ($itemReference instanceof HasInventoryItem) {
                $itemKey = $itemReference->getMorphClass().':'.(string) $itemReference->getKey();
                $movement['item_id'] = $resolvedItems->get($itemKey)?->id;
                unset($movement['item']);
            }

            foreach (['location', 'to_location'] as $locationField) {
                $locationReference = $movement[$locationField] ?? $movement[$locationField.'_id'] ?? null;
                if (!$locationReference instanceof HasInventoryLocation) {
                    continue;
                }

                $locationKey = $locationReference->getMorphClass().':'.(string) $locationReference->getKey();
                $movement[$locationField.'_id'] = $resolvedLocations->get($locationKey)?->id;
                unset($movement[$locationField]);
            }

            return $movement;
        })->values()->all();

        return $data;
    }

    /**
     * @param  Collection<string, InventoryItem>  $items
     * @return Collection<int, MovementExecutionContextData>
     */
    protected function buildMovementContexts(TransactionData $transaction, Collection $items): Collection
    {
        return $transaction->movements->map(function (MovementData $movement) use ($items): MovementExecutionContextData {
            $item = $items->get($movement->itemId);

            return MovementExecutionContextData::fromArray([
                'movement'         => $movement,
                'item'             => $item,
                'quantity_in_base' => $this->masterInterface->convertUnit(
                    $movement->quantity,
                    $movement->unitCode,
                    $item->base_unit_code
                ),
            ]);
        });
    }

    /**
     * @param  Collection<int, MovementExecutionContextData>  $movementContexts
     * @param  list<int>  $reblockedMovements  The movements whose new lot goes straight back to the transaction's reference: they reverse a delivery of blocked goods.
     */
    protected function processInMovements(InventoryTransaction $tx, Collection $movementContexts, array $reblockedMovements = []): void
    {
        foreach ($movementContexts as $index => $context) {
            $stock = $this->applyInbound(
                tx: $tx,
                context: $context,
                stockMetadata: $context->movement->stockMetadata,
            );

            if (in_array($index, $reblockedMovements, true)) {
                $this->blockLot($tx, $context, $this->shareStock($stock), $stock->quantity);
            }
        }
    }

    /**
     * @param  Collection<int, MovementExecutionContextData>  $movementContexts
     */
    protected function processOutMovements(InventoryTransaction $tx, Collection $movementContexts): void
    {
        $this->eachReportingShortages($movementContexts, function (MovementExecutionContextData $context) use ($tx): void {
            if ($context->movement->isFromBlocked) {
                $this->applyBlockedDeduction($tx, $context);

                return;
            }

            $this->applyDeduction(
                tx: $tx,
                context: $context,
                quantityToDeduct: $context->quantityInBase,
            );
        });
    }

    /**
     * Sets goods aside for the transaction's reference: each lot taken, in the order an outgoing
     * movement would take it, moves the quantity from its `remaining` to its `blocked`.
     *
     * @param  Collection<int, MovementExecutionContextData>  $movementContexts
     */
    protected function processBlockMovements(InventoryTransaction $tx, Collection $movementContexts): void
    {
        $this->eachReportingShortages($movementContexts, function (MovementExecutionContextData $context) use ($tx): void {
            $movement = $context->movement;
            $stocks = $this->resolveStocksForDeduction($movement, $context->item);
            $this->assertCovers($context, $context->quantityInBase, (string) $stocks->sum('remaining'), blocked: false);

            $toBlock = (int) $context->quantityInBase;
            foreach ($stocks as $stock) {
                if ($toBlock <= 0) {
                    break;
                }

                $quantity = min($toBlock, $stock->remaining);
                if ($quantity > 0) {
                    $this->blockLot($tx, $context, $stock, $quantity);
                    $toBlock -= $quantity;
                }
            }
        });
    }

    /**
     * Gives back to the lots' `remaining` what the transaction's reference has blocked.
     *
     * @param  Collection<int, MovementExecutionContextData>  $movementContexts
     */
    protected function processReleaseMovements(InventoryTransaction $tx, Collection $movementContexts): void
    {
        $this->eachReportingShortages($movementContexts, function (MovementExecutionContextData $context) use ($tx): void {
            $this->consumeBlocks($tx, $context, function (InventoryStock $stock, int $quantity) use ($tx, $context): void {
                $stock->blocked -= $quantity;
                $stock->remaining += $quantity;
                $stock->save();

                $this->recordLotMovement($tx, $context, $stock, MovementType::Release, $quantity, $quantity * $stock->unit_cost);
            });
        });
    }

    /**
     * Takes out of the stock what the transaction's reference has blocked, as an outgoing movement
     * does from the lots' `remaining`.
     */
    protected function applyBlockedDeduction(InventoryTransaction $tx, MovementExecutionContextData $context): void
    {
        $this->consumeBlocks($tx, $context, function (InventoryStock $stock, int $quantity) use ($tx, $context): void {
            $breakdown = $this->takeCost($stock, $quantity);
            $stock->blocked -= $quantity;
            $stock->save();

            $this->recordLotMovement($tx, $context, $stock, MovementType::Out, $quantity, CostBreakdown::cost($breakdown), isFromBlocked: true, costBreakdown: $breakdown);
        });
    }

    /**
     * Walks the blocks the transaction's reference holds on the movement's item and location, in the
     * order an outgoing movement takes the lots, handing each lot the quantity taken from its block.
     * What the movement must leave blocked on a lot is not there for it.
     *
     * @param  Closure(InventoryStock, int): void  $take
     *
     * @throws InsufficientStockException If the reference has blocked less than the movement asks, what it must leave aside.
     */
    protected function consumeBlocks(InventoryTransaction $tx, MovementExecutionContextData $context, Closure $take): void
    {
        $blocks = $this->resolveBlocks($tx, $context);
        $available = fn (InventoryStockBlock $block): int => max(0, $block->quantity - ($context->movement->leaveBlocked[$block->stock_id] ?? 0));
        $this->assertCovers($context, $context->quantityInBase, (string) $blocks->sum($available), blocked: true);

        $toTake = (int) $context->quantityInBase;
        foreach ($blocks as $block) {
            if ($toTake <= 0) {
                break;
            }

            $quantity = min($toTake, $available($block));
            if ($quantity <= 0) {
                continue;
            }

            $block->quantity -= $quantity;
            $block->quantity === 0 ? $block->delete() : $block->save();

            $take($block->stock, $quantity);
            $toTake -= $quantity;
        }
    }

    /**
     * Moves part of a lot from its `remaining` to its `blocked`, held by the transaction's reference.
     */
    protected function blockLot(InventoryTransaction $tx, MovementExecutionContextData $context, InventoryStock $stock, int $quantity): void
    {
        $stock->remaining -= $quantity;
        $stock->blocked += $quantity;
        $stock->save();

        $block = InventoryStockBlock::query()
            ->where('organization_id', $stock->organization_id)
            ->where('stock_id', $stock->id)
            ->where('reference_type', $tx->reference_type)
            ->where('reference_id', $tx->reference_id)
            ->lockForUpdate()
            ->first() ?? new InventoryStockBlock([
                'organization_id' => $stock->organization_id,
                'stock_id'        => $stock->id,
                'reference_type'  => $tx->reference_type,
                'reference_id'    => $tx->reference_id,
                'quantity'        => 0,
            ]);
        $block->quantity += $quantity;
        $block->save();

        $this->blockSelectionCache = [];

        $this->recordLotMovement($tx, $context, $stock, MovementType::Block, $quantity, $quantity * $stock->unit_cost);
    }

    /**
     * Takes out of a lot's value the piece of its cost these goods carry. Called before the goods
     * leave the lot, since what already left is read from it.
     *
     * @return array<array-key, array<string, mixed>>
     */
    protected function takeCost(InventoryStock $stock, int $quantity): array
    {
        $breakdown = ProportionalSplit::pieces(
            $stock->cost_breakdown,
            held: $stock->quantity,
            // not `on_hand`: the database computes it, so it is stale on a lot this transaction already used
            taken: $stock->quantity - $stock->remaining - $stock->blocked,
            taking: $quantity,
        );
        $stock->on_hand_cost -= CostBreakdown::cost($breakdown);

        return $breakdown;
    }

    /** @param array<array-key, array<string, mixed>>|null $costBreakdown */
    protected function recordLotMovement(
        InventoryTransaction $tx,
        MovementExecutionContextData $context,
        InventoryStock $stock,
        MovementType $type,
        int $quantity,
        int $totalCost,
        bool $isFromBlocked = false,
        ?array $costBreakdown = null,
    ): InventoryMovement {
        $movement = InventoryMovement::create([
            'organization_id'         => currentOrganizationId(),
            'movement_type'           => $type,
            'transaction_id'          => $tx->id,
            'item_id'                 => $stock->item_id,
            'location_id'             => $stock->location_id,
            'stock_id'                => $stock->id,
            'quantity'                => $quantity,
            'base_unit_code'          => $stock->base_unit_code,
            'total_cost'              => $totalCost,
            'cost_breakdown'          => $costBreakdown,
            'currency_code'           => $stock->currency_code,
            'expiration_date'         => $stock->expiration_date,
            'metadata'                => $context->movement->metadata,
            'stock_metadata_snapshot' => $stock->metadata,
            'exchange_metadata'       => $stock->exchange_metadata,
            'is_from_blocked'         => $isFromBlocked,
        ]);
        $movement->setRelation('stock', $stock);

        return $movement;
    }

    /**
     * @throws InsufficientStockException
     */
    protected function assertCovers(MovementExecutionContextData $context, string $requested, string $available, bool $blocked): void
    {
        if (bccomp($requested, $available, 10) <= 0) {
            return;
        }

        $movement = $context->movement;
        $baseUnit = $context->item->base_unit_code;
        $arguments = [
            $movement->itemId,
            $movement->locationId,
            Decimal::normalize($this->masterInterface->convertUnit($requested, $baseUnit, $movement->unitCode)),
            Decimal::normalize($this->masterInterface->convertUnit($available, $baseUnit, $movement->unitCode)),
            $movement->unitCode,
        ];

        throw $blocked ? InsufficientStockException::forBlockedMovement(...$arguments) : InsufficientStockException::forMovement(...$arguments);
    }

    /**
     * The blocks of the transaction's reference on the movement's item and location, locked with
     * their lots, in the movement's deduction order; a manual movement keeps only its lots.
     *
     * @return Collection<int, InventoryStockBlock>
     */
    protected function resolveBlocks(InventoryTransaction $tx, MovementExecutionContextData $context): Collection
    {
        $movement = $context->movement;
        $strategy = $this->resolveDeductionStrategy($movement, $context->item);
        $cacheKey = $tx->reference_type.'|'.$tx->reference_id.'|'.$this->buildStockSelectionCacheKey($movement, $strategy);

        if (isset($this->blockSelectionCache[$cacheKey])) {
            return $this->blockSelectionCache[$cacheKey]->filter(fn (InventoryStockBlock $block): bool => $block->exists)->values();
        }

        $query = InventoryStockBlock::query()
            ->select('inventory_stock_blocks.*')
            ->join('inventory_stocks', 'inventory_stocks.id', '=', 'inventory_stock_blocks.stock_id')
            ->where('inventory_stock_blocks.organization_id', currentOrganizationId())
            ->where('inventory_stock_blocks.reference_type', $tx->reference_type)
            ->where('inventory_stock_blocks.reference_id', $tx->reference_id)
            ->where('inventory_stocks.item_id', $movement->itemId)
            ->where('inventory_stocks.location_id', $movement->locationId)
            ->lockForUpdate();

        $blocks = match ($strategy) {
            DeductionStrategy::Fifo => $query->orderBy('inventory_stocks.created_at')->orderBy('inventory_stocks.id')->get(),
            DeductionStrategy::Fefo => $query->orderByRaw('inventory_stocks.expiration_date ASC NULLS LAST')
                ->orderBy('inventory_stocks.created_at')->orderBy('inventory_stocks.id')->get(),
            DeductionStrategy::Manual => $query->whereIn('inventory_stocks.id', $movement->stockIds ?? [])->get()
                ->sortBy(fn (InventoryStockBlock $block): int|false => array_search($block->stock_id, $movement->stockIds ?? [], true))
                ->values(),
        };

        $stocks = InventoryStock::query()->whereIn('id', $blocks->pluck('stock_id'))->get()->keyBy('id');

        return $this->blockSelectionCache[$cacheKey] = $blocks->map(fn (InventoryStockBlock $block): InventoryStockBlock => $this->lockedBlocks[$block->id]
            ??= $block->setRelation('stock', $this->shareStock($stocks->get($block->stock_id))));
    }

    protected function shareStock(InventoryStock $stock): InventoryStock
    {
        return $this->lockedStocks[$stock->id] ??= $stock;
    }

    /**
     * Applies every movement, setting aside the ones that lack stock, then refuses the transaction
     * with all their shortages at once. A movement set aside moves nothing, so the ones after it
     * see the stock it would have taken; the transaction is rolled back anyway.
     *
     * @param  Collection<int, MovementExecutionContextData>  $movementContexts
     * @param  Closure(MovementExecutionContextData, int): void  $apply
     *
     * @throws InsufficientStockException
     */
    protected function eachReportingShortages(Collection $movementContexts, Closure $apply): void
    {
        $shortages = [];
        foreach ($movementContexts as $index => $context) {
            try {
                $apply($context, $index);
            } catch (InsufficientStockException $shortage) {
                $shortages[$index] = $shortage;
            }
        }

        if ($shortages !== []) {
            throw InsufficientStockException::forMovements($shortages);
        }
    }

    /**
     * @param  Collection<int, MovementExecutionContextData>  $movementContexts
     */
    protected function processAdjustmentMovements(InventoryTransaction $tx, Collection $movementContexts): void
    {
        $this->holdAdjustments($movementContexts->map(fn (MovementExecutionContextData $context): string => $context->movement->locationId)->unique()->values()->all());

        $this->eachReportingShortages($movementContexts, function (MovementExecutionContextData $context, int $index) use ($tx): void {
            $movement = $context->movement;
            $currentStocks = $this->resolveStocksForAdjustment($movement);
            $onHand = (string) $currentStocks->sum(fn (InventoryStock $stock): int => $stock->remaining + $stock->blocked);

            $this->assertStockIsExpected($context, $onHand);
            $this->assertCountCoversBlocked($context, $currentStocks);

            $change = bcsub($context->quantityInBase, $onHand, 0);

            match (bccomp($change, '0', 0)) {
                1       => $this->adjustUp($tx, $context, $index, $currentStocks, $change),
                -1      => $this->adjustDown($tx, $context, $index, bcsub('0', $change, 0)),
                default => throw new AdjustmentNoOpException($movement->itemId, $movement->locationId),
            };
        });
    }

    /**
     * The goods found enter at the average cost of those on hand, or at the cost the caller gives
     * when there are none to take an average from.
     *
     * @param  Collection<int, InventoryStock>  $currentStocks
     */
    protected function adjustUp(InventoryTransaction $tx, MovementExecutionContextData $context, int $index, Collection $currentStocks, string $quantity): void
    {
        $movement = $context->movement;
        $currencyCode = $this->organizationInterface->functionalCurrency(currentOrganizationId())->code;
        $averageCost = $this->resolveAdjustmentAverageCost($currentStocks, $currencyCode, $quantity);

        if ($averageCost === null && $movement->totalCost === null) {
            throw AdjustmentAverageCostUnavailableException::stockUnavailable($movement->itemId, $movement->locationId, $currencyCode);
        }

        $errors = LotExpirationRules::errors($context->item, $movement->expirationDate !== null, $movement->expirationUnknown);

        if ($averageCost !== null && $movement->totalCost !== null) {
            $errors['total_cost'] = __('inventory::validation.adjustment_total_cost_prohibited');
        }

        $this->refuseMovement($index, $errors);

        $this->applyInbound(
            tx: $tx,
            context: $context,
            quantityOverrideInBase: $quantity,
            totalCost: $averageCost,
            currencyCode: $currencyCode,
            stockMetadata: $movement->stockMetadata,
        );
    }

    protected function adjustDown(InventoryTransaction $tx, MovementExecutionContextData $context, int $index, string $quantity): void
    {
        $movement = $context->movement;
        $errors = [];

        if ($movement->totalCost !== null) {
            $errors['total_cost'] = __('inventory::validation.adjustment_total_cost_prohibited');
        }

        if ($this->resolveDeductionStrategy($movement, $context->item) === DeductionStrategy::Manual && empty($movement->stockIds)) {
            $errors['stock_ids'] = __('inventory::validation.manual_stock_ids_required');
        }

        $this->refuseMovement($index, $errors);

        $this->applyDeduction(tx: $tx, context: $context, quantityToDeduct: $quantity);
    }

    /**
     * @param  array<string, string>  $errors  The message of each refused field of the movement
     *
     * @throws ValidationException
     */
    protected function refuseMovement(int $index, array $errors): void
    {
        if ($errors !== []) {
            throw ValidationException::withMessages(Arr::prependKeysWith($errors, "movements.{$index}."));
        }
    }

    /**
     * @param  Collection<int, MovementExecutionContextData>  $movementContexts
     */
    protected function processTransferMovements(InventoryTransaction $tx, Collection $movementContexts): void
    {
        $this->eachReportingShortages($movementContexts, function (MovementExecutionContextData $context) use ($tx): void {
            $linkId = Str::uuid()->toString();
            $destinationContext = $this->buildTransferDestinationContext($context);
            $deductedMovements = $this->applyDeduction(
                tx: $tx,
                context: $context,
                quantityToDeduct: $context->quantityInBase,
                linkId: $linkId,
            );

            foreach ($deductedMovements as $deductedMovement) {
                $this->applyInbound(
                    tx: $tx,
                    context: $this->withTransferExpiration(
                        $destinationContext,
                        $deductedMovement->expiration_date,
                    ),
                    quantityOverrideInBase: (string) $deductedMovement->quantity,
                    totalCost: $deductedMovement->total_cost,
                    costBreakdown: $deductedMovement->cost_breakdown,
                    currencyCode: $deductedMovement->currency_code,
                    stockMetadata: $deductedMovement->stock_metadata_snapshot,
                    exchangeMetadata: $deductedMovement->exchange_metadata,
                    linkId: $linkId,
                );
            }
        });
    }

    /**
     * Replays persisted transfer allocations when reversing a transfer.
     *
     * @param  array<int, array{outbound: array<int, array<string, mixed>>, inbound: array<int, array<string, mixed>>}>  $batches
     * @param  Collection<int, MovementExecutionContextData>  $movementContexts
     */
    protected function processTransferReversalMovements(
        InventoryTransaction $tx,
        array $batches,
        Collection $movementContexts,
    ): void {
        foreach ($batches as $batch) {
            $linkId = Str::uuid()->toString();

            foreach ($batch['outbound'] as $movementData) {
                $template = $movementContexts->first(
                    fn (MovementExecutionContextData $context): bool => $context->movement->itemId === $movementData['item_id']
                        && $context->movement->locationId === $movementData['location_id']
                );

                if (!$template) {
                    throw ReversalException::inconsistentMovement((string) $movementData['movement_id']);
                }

                $this->applyExactReversalDeduction($tx, $movementData, $linkId);
            }

            foreach ($batch['inbound'] as $movementData) {
                $template = $movementContexts->first(
                    fn (MovementExecutionContextData $context): bool => $context->movement->itemId === $movementData['item_id']
                );

                if (!$template || $movementData['currency_code'] === null) {
                    throw ReversalException::inconsistentMovement((string) $movementData['movement_id']);
                }

                $context = MovementExecutionContextData::fromArray([
                    'movement' => MovementData::fromArray([
                        'item_id'           => $movementData['item_id'],
                        'location_id'       => $movementData['location_id'],
                        'type'              => MovementType::In,
                        'quantity'          => (string) $movementData['quantity'],
                        'unit_code'         => $movementData['base_unit_code'],
                        'total_cost'        => (int) $movementData['total_cost'],
                        'currency_code'     => $movementData['currency_code'],
                        'expiration_date'   => $movementData['expiration_date'],
                        'metadata'          => $movementData['metadata'],
                        'stock_metadata'    => $movementData['stock_metadata'],
                        'exchange_metadata' => $movementData['exchange_metadata'] ?? null,
                    ], $this->masterInterface, costsInMinor: true),
                    'item'             => $template->item,
                    'quantity_in_base' => (string) $movementData['quantity'],
                ]);

                $this->applyInbound(
                    tx: $tx,
                    context: $context,
                    totalCost: (int) $movementData['total_cost'],
                    costBreakdown: $movementData['cost_breakdown'],
                    currencyCode: $movementData['currency_code'],
                    stockMetadata: $movementData['stock_metadata'],
                    exchangeMetadata: $movementData['exchange_metadata'] ?? null,
                    linkId: $linkId,
                );
            }
        }
    }

    protected function buildTransferDestinationContext(MovementExecutionContextData $context): MovementExecutionContextData
    {
        $movement = $context->movement;
        $destinationMovement = MovementData::fromArray([
            'item_id'     => $movement->itemId,
            'location_id' => $movement->toLocationId,
            'type'        => MovementType::In,
            'quantity'    => $movement->quantity,
            'unit_code'   => $movement->unitCode,
            'metadata'    => $movement->metadata,
        ], $this->masterInterface);

        return MovementExecutionContextData::fromArray([
            'movement'         => $destinationMovement,
            'item'             => $context->item,
            'quantity_in_base' => $context->quantityInBase,
        ]);
    }

    protected function withTransferExpiration(
        MovementExecutionContextData $context,
        ?CarbonImmutable $expirationDate,
    ): MovementExecutionContextData {
        $movement = $context->movement;

        return MovementExecutionContextData::fromArray([
            'movement' => MovementData::fromArray([
                'item_id'         => $movement->itemId,
                'location_id'     => $movement->locationId,
                'type'            => $movement->type,
                'quantity'        => $movement->quantity,
                'unit_code'       => $movement->unitCode,
                'expiration_date' => $expirationDate,
                'metadata'        => $movement->metadata,
            ], $this->masterInterface),
            'item'             => $context->item,
            'quantity_in_base' => $context->quantityInBase,
        ]);
    }

    /** @param array<array-key, array<string, mixed>>|null $costBreakdown */
    protected function applyInbound(
        InventoryTransaction $tx,
        MovementExecutionContextData $context,
        ?string $quantityOverrideInBase = null,
        ?int $totalCost = null,
        ?array $costBreakdown = null,
        ?string $currencyCode = null,
        ?array $stockMetadata = null,
        ?array $exchangeMetadata = null,
        ?string $linkId = null,
    ): InventoryStock {
        $organizationId = currentOrganizationId();
        $movement = $context->movement;
        $item = $context->item;
        $quantityInBase = $quantityOverrideInBase ?? $context->quantityInBase;
        $quantity = (int) $quantityInBase;
        $resolvedCurrencyCode = $currencyCode ?? $movement->currencyCode;
        $resolvedTotalCost = $totalCost ?? $movement->totalCost;

        if ($resolvedTotalCost === null) {
            throw new InboundCostRequiredException($movement->itemId, $movement->locationId);
        }

        $stock = InventoryStock::create([
            'organization_id'   => $organizationId,
            'item_id'           => $movement->itemId,
            'location_id'       => $movement->locationId,
            'unit_cost'         => intdiv($resolvedTotalCost, $quantity),
            'total_cost'        => $resolvedTotalCost,
            'on_hand_cost'      => $resolvedTotalCost,
            'cost_breakdown'    => $costBreakdown ?? $movement->costBreakdown ?? CostBreakdown::base($resolvedTotalCost),
            'currency_code'     => $resolvedCurrencyCode,
            'quantity'          => $quantity,
            'remaining'         => $quantity,
            'blocked'           => 0,
            'base_unit_code'    => $item->base_unit_code,
            'expiration_date'   => $movement->expirationDate,
            'metadata'          => $stockMetadata,
            'exchange_metadata' => $exchangeMetadata ?? $movement->exchangeMetadata,
        ]);

        InventoryMovement::create([
            'organization_id'   => $organizationId,
            'movement_type'     => MovementType::In,
            'transaction_id'    => $tx->id,
            'link_id'           => $linkId,
            'item_id'           => $movement->itemId,
            'location_id'       => $movement->locationId,
            'stock_id'          => $stock->id,
            'quantity'          => $quantity,
            'base_unit_code'    => $item->base_unit_code,
            'total_cost'        => $resolvedTotalCost,
            'currency_code'     => $resolvedCurrencyCode,
            'expiration_date'   => $movement->expirationDate,
            'metadata'          => $movement->metadata,
            'exchange_metadata' => $exchangeMetadata ?? $movement->exchangeMetadata,
        ]);

        return $stock;
    }

    protected function applyDeduction(
        InventoryTransaction $tx,
        MovementExecutionContextData $context,
        string $quantityToDeduct,
        ?Collection $stocks = null,
        ?string $linkId = null
    ): Collection {
        $movement = $context->movement;
        $item = $context->item;

        $stocks ??= $this->resolveStocksForDeduction($movement, $item);

        $totalAvailable = (string) $stocks->sum('remaining');

        if (bccomp($quantityToDeduct, $totalAvailable, 10) > 0) {
            throw InsufficientStockException::forMovement(
                $movement->itemId,
                $movement->locationId,
                Decimal::normalize($this->masterInterface->convertUnit($quantityToDeduct, $item->base_unit_code, $movement->unitCode)),
                Decimal::normalize($this->masterInterface->convertUnit($totalAvailable, $item->base_unit_code, $movement->unitCode)),
                $movement->unitCode
            );
        }

        $remainingToDeduct = $quantityToDeduct;
        /** @var Collection<int, InventoryMovement> $movements */
        $movements = collect();

        foreach ($stocks as $stock) {
            if (bccomp($remainingToDeduct, '0', 10) <= 0) {
                break;
            }

            // emptied by an earlier movement of this transaction
            if ($stock->remaining === 0) {
                continue;
            }

            $stockRemaining = (string) $stock->remaining;
            $stockMetadataSnapshot = $stock->metadata;
            $deduction = bccomp($remainingToDeduct, $stockRemaining, 10) >= 0
                ? $stockRemaining
                : $remainingToDeduct;

            $breakdown = $this->takeCost($stock, (int) $deduction);
            $stock->remaining = (int) bcsub($stockRemaining, $deduction, 0);
            $stock->save();

            $outMovement = InventoryMovement::create([
                'organization_id'         => currentOrganizationId(),
                'movement_type'           => MovementType::Out,
                'transaction_id'          => $tx->id,
                'link_id'                 => $linkId,
                'item_id'                 => $movement->itemId,
                'location_id'             => $movement->locationId,
                'stock_id'                => $stock->id,
                'quantity'                => (int) $deduction,
                'base_unit_code'          => $item->base_unit_code,
                'total_cost'              => CostBreakdown::cost($breakdown),
                'cost_breakdown'          => $breakdown,
                'currency_code'           => $stock->currency_code,
                'expiration_date'         => $stock->expiration_date,
                'metadata'                => $movement->metadata,
                'stock_metadata_snapshot' => $stockMetadataSnapshot,
                'exchange_metadata'       => $stock->exchange_metadata,
            ]);

            $outMovement->setRelation('stock', $stock);
            $movements->push($outMovement);

            $remainingToDeduct = bcsub($remainingToDeduct, $deduction, 10);
        }

        return $movements;
    }

    /**
     * Takes back a whole lot a transfer brought, refused once some of it was used.
     *
     * @param  array<string, mixed>  $movementData
     */
    protected function applyExactReversalDeduction(
        InventoryTransaction $tx,
        array $movementData,
        string $linkId,
    ): void {
        $stock = InventoryStock::query()
            ->where('organization_id', currentOrganizationId())
            ->whereKey($movementData['stock_id'])
            ->lockForUpdate()
            ->first();

        if (!$stock || $stock->item_id !== $movementData['item_id'] || $stock->location_id !== $movementData['location_id']) {
            throw ReversalException::inconsistentMovement((string) $movementData['movement_id']);
        }

        if ((int) $stock->remaining < (int) $movementData['quantity']) {
            throw ReversalException::stockAlreadyUsed(
                movementId: (string) $movementData['movement_id'],
                stockId: (string) $stock->id,
                requested: (string) $movementData['quantity'],
                remaining: (string) $stock->remaining,
            );
        }

        $breakdown = $this->takeCost($stock, (int) $movementData['quantity']);
        $stock->remaining -= (int) $movementData['quantity'];
        $stock->save();

        $outMovement = InventoryMovement::create([
            'organization_id'         => currentOrganizationId(),
            'movement_type'           => MovementType::Out,
            'transaction_id'          => $tx->id,
            'link_id'                 => $linkId,
            'item_id'                 => $movementData['item_id'],
            'location_id'             => $movementData['location_id'],
            'stock_id'                => $stock->id,
            'quantity'                => (int) $movementData['quantity'],
            'base_unit_code'          => $movementData['base_unit_code'],
            'total_cost'              => CostBreakdown::cost($breakdown),
            'cost_breakdown'          => $breakdown,
            'currency_code'           => $movementData['currency_code'],
            'expiration_date'         => $stock->expiration_date,
            'metadata'                => $movementData['metadata'],
            'stock_metadata_snapshot' => $stock->metadata,
            'exchange_metadata'       => $stock->exchange_metadata,
        ]);

        $outMovement->setRelation('stock', $stock);
    }

    /**
     * The lots of the movement's item and location that hold goods, blocked or not.
     *
     * @return Collection<int, InventoryStock>
     */
    protected function resolveStocksForAdjustment(MovementData $movement): Collection
    {
        return InventoryStock::query()
            ->where('item_id', $movement->itemId)
            ->where('organization_id', currentOrganizationId())
            ->where('location_id', $movement->locationId)
            ->where('on_hand', '>', 0)
            ->lockForUpdate()
            ->get()
            ->map(fn (InventoryStock $stock): InventoryStock => $this->shareStock($stock));
    }

    /**
     * An adjustment made from an outdated quantity would undo what moved since.
     *
     * @throws AdjustmentStockChangedException
     */
    protected function assertStockIsExpected(MovementExecutionContextData $context, string $onHand): void
    {
        $movement = $context->movement;
        if ($movement->expectedQuantity === null) {
            return;
        }

        $onHand = $this->masterInterface->convertUnit($onHand, $context->item->base_unit_code, $movement->unitCode);
        if (bccomp($movement->expectedQuantity, $onHand, 10) !== 0) {
            throw AdjustmentStockChangedException::forMovement(
                $movement->itemId,
                $movement->locationId,
                Decimal::normalize($movement->expectedQuantity),
                Decimal::normalize($onHand),
                $movement->unitCode,
            );
        }
    }

    /**
     * An adjustment changes only what is not blocked: a count below the blocked goods is refused,
     * naming the references holding them.
     *
     * @param  Collection<int, InventoryStock>  $stocks
     *
     * @throws AdjustmentBelowBlockedException
     */
    protected function assertCountCoversBlocked(MovementExecutionContextData $context, Collection $stocks): void
    {
        $blocked = (string) $stocks->sum('blocked');
        if (bccomp($context->quantityInBase, $blocked, 10) >= 0) {
            return;
        }

        $movement = $context->movement;
        $baseUnit = $context->item->base_unit_code;
        $inMovementUnit = fn (string $quantity): string => Decimal::normalize($this->masterInterface->convertUnit($quantity, $baseUnit, $movement->unitCode));

        $blocks = InventoryStockBlock::query()
            ->where('organization_id', currentOrganizationId())
            ->whereIn('stock_id', $stocks->pluck('id'))
            ->groupBy('reference_type', 'reference_id')
            ->orderBy('reference_type')->orderBy('reference_id')
            ->selectRaw('reference_type, reference_id, sum(quantity) as quantity')
            ->toBase()
            ->get()
            ->map(fn (object $block): array => [
                'reference_type' => (string) $block->reference_type,
                'reference_id'   => (string) $block->reference_id,
                'quantity'       => $inMovementUnit((string) $block->quantity),
            ])
            ->values()
            ->all();

        throw AdjustmentBelowBlockedException::forMovement(
            $movement->itemId,
            $movement->locationId,
            $inMovementUnit($context->quantityInBase),
            $inMovementUnit($blocked),
            $movement->unitCode,
            $blocks,
        );
    }

    /**
     * What a quantity is worth at the average cost of the goods on hand, null when there are none.
     *
     * @param  Collection<int, InventoryStock>  $stocks
     */
    protected function resolveAdjustmentAverageCost(Collection $stocks, string $currencyCode, string $quantityToAdd): ?int
    {
        $currencyStocks = $stocks->where('currency_code', $currencyCode);
        $currentQuantity = '0';
        $currentValue = '0';

        foreach ($currencyStocks as $stock) {
            $currentQuantity = bcadd($currentQuantity, (string) ($stock->remaining + $stock->blocked), 0);
            $currentValue = bcadd($currentValue, (string) $stock->on_hand_cost, 0);
        }

        if (bccomp($currentQuantity, '0', 0) <= 0) {
            return null;
        }

        return (int) bcdiv(
            bcmul($currentValue, $quantityToAdd, 0),
            $currentQuantity,
            0
        );
    }

    protected function resolveStocksForDeduction(MovementData $movement, InventoryItem $item): Collection
    {
        $strategy = $this->resolveDeductionStrategy($movement, $item);
        $cacheKey = $this->buildStockSelectionCacheKey($movement, $strategy);

        if (isset($this->stockSelectionCache[$cacheKey])) {
            return $this->stockSelectionCache[$cacheKey];
        }

        $query = InventoryStock::where('item_id', $movement->itemId)
            ->where('organization_id', currentOrganizationId())
            ->where('location_id', $movement->locationId)
            ->where('remaining', '>', 0)
            ->lockForUpdate();

        $stocks = match ($strategy) {
            DeductionStrategy::Fifo => $query->orderBy('created_at', 'asc')->get(),
            DeductionStrategy::Fefo => $query->orderByRaw('expiration_date ASC NULLS LAST')
                ->orderBy('created_at', 'asc')->get(),
            DeductionStrategy::Manual => $this->orderStocksManually(
                $query->whereIn('id', $movement->stockIds)->get(),
                $movement->stockIds ?? [],
            ),
        };

        return $this->stockSelectionCache[$cacheKey] = $stocks->map(fn (InventoryStock $stock): InventoryStock => $this->shareStock($stock));
    }

    protected function resolveDeductionStrategy(MovementData $movement, InventoryItem $item): DeductionStrategy
    {
        return $movement->strategy
            ?? $item->deduction_strategy
            ?? ($item->is_expirable ? DeductionStrategy::Fefo : DeductionStrategy::Fifo);
    }

    protected function buildStockSelectionCacheKey(MovementData $movement, DeductionStrategy $strategy): string
    {
        return implode('|', [
            $movement->itemId,
            $movement->locationId,
            $strategy->value,
            implode(',', $movement->stockIds ?? []),
        ]);
    }

    /**
     * @param  Collection<int, InventoryStock>  $stocks
     * @param  array<int, string>  $stockIds
     * @return Collection<int, InventoryStock>
     */
    protected function orderStocksManually(Collection $stocks, array $stockIds): Collection
    {
        $indexedStocks = $stocks->keyBy('id');

        return collect($stockIds)
            ->unique()
            ->map(fn (string $stockId): ?InventoryStock => $indexedStocks->get($stockId))
            ->filter()
            ->values();
    }
}
