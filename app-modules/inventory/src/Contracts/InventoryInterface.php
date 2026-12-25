<?php

declare(strict_types=1);

namespace Lahatre\Inventory\Contracts;

use Illuminate\Support\Collection;
use Lahatre\Inventory\Data\InventoryItemConfigurationData;
use Lahatre\Inventory\Data\InventoryLocationConfigurationData;
use Lahatre\Inventory\Enums\TransactionType;
use Lahatre\Inventory\Models\InventoryItem;
use Lahatre\Inventory\Models\InventoryLocation;
use Lahatre\Inventory\Models\InventoryMovement;
use Lahatre\Inventory\Models\InventoryTransaction;

interface InventoryInterface
{
    public function createLocation(HasInventoryLocation $model, ?InventoryLocationConfigurationData $configuration = null): InventoryLocation;

    /**
     * @param  array<int, HasInventoryLocation>|Collection<int, HasInventoryLocation>  $models
     * @param  array<string, InventoryLocationConfigurationData>|Collection<string, InventoryLocationConfigurationData>  $configurations
     * @return Collection<int, InventoryLocation>
     */
    public function createManyLocations(array|Collection $models, array|Collection $configurations = []): Collection;

    public function createItem(HasInventoryItem $model, ?InventoryItemConfigurationData $configuration = null): InventoryItem;

    /**
     * @param  array<int, HasInventoryItem>|Collection<int, HasInventoryItem>  $models
     * @return Collection<int, InventoryItem>
     */
    public function createManyItems(array|Collection $models, array|Collection $configurations = []): Collection;

    /**
     * @param  array{is_active?: bool}  $data
     */
    public function updateLocation(HasInventoryLocation $model, array $data): InventoryLocation;

    /**
     * @param  array{sku?: string, stock_tracking_enabled?: bool, is_expirable?: bool, deduction_strategy?: string}  $data
     */
    public function updateItem(HasInventoryItem $model, array $data): InventoryItem;

    public function deleteLocation(HasInventoryLocation $model): void;

    public function deleteItem(HasInventoryItem $model): void;

    /**
     * Deletes the inventory items of the given models, all or none, with a
     * fixed number of queries whatever their count.
     *
     * @param  array<int, HasInventoryItem>|Collection<int, HasInventoryItem>  $models
     */
    public function deleteManyItems(array|Collection $models): void;

    /**
     * An entry may say what its cost is made of (`cost_breakdown`, see `CostBreakdown`): amounts are
     * in minor units of its currency, and the parts that are a cost add up to its total cost. An
     * outgoing movement carries the piece of its lot's breakdown it took.
     *
     * @param array{
     *     idempotency_key: string,
     *     reference_type: string,
     *     reference_id: string,
     *     transaction_type: TransactionType|string,
     *     metadata?: array,
     *     movements: array<int, array{
     *         item?: HasInventoryItem,
     *         item_id?: string,
     *         location?: HasInventoryLocation,
     *         location_id?: string,
     *         to_location_id?: string,
     *         quantity: int|float|string,
     *         expected_quantity?: int|float|string,
     *         unit_code: string,
     *         total_cost?: int|float|string,
     *         currency_code?: string,
     *         cost_breakdown?: list<array<string, mixed>>,
     *         expiration_date?: string|\DateTimeInterface,
     *         expiration_unknown?: bool,
     *         metadata?: array,
     *         stock_metadata?: array
     *     }>
     * } $data
     * @param  array<int|string, mixed>  $with
     * @param  array<string, string>|null  $errorKeyMap
     */
    public function recordTransaction(array $data, array $with = ['movements'], ?array $errorKeyMap = null): InventoryTransaction;

    /**
     * @param  array<string, string>|null  $errorKeyMap
     */
    public function previewTransaction(array $data, ?array $errorKeyMap = null): void;

    /**
     * @param  array<string, string>|null  $errorKeyMap
     */
    public function reverseTransaction(string $originalTransactionId, ?array $metadata = null, array $with = ['movements'], ?array $errorKeyMap = null): InventoryTransaction;

    /**
     * @param  array<string, string>|null  $errorKeyMap
     */
    public function previewReversal(string $originalTransactionId, ?array $metadata = null, ?array $errorKeyMap = null): void;

    /**
     * The movements of transactions, one per lot touched, in the order they were recorded. Each has
     * its `item`, and its `stock`, whose expiration date may have been corrected since the movement
     * kept it.
     *
     * @param  list<string>  $transactionIds
     * @return Collection<int, InventoryMovement>
     */
    public function movementsOf(array $transactionIds): Collection;

    /**
     * What a reference has blocked of each lot, in base units; a lot it holds nothing of is left out.
     *
     * @param  list<string>  $stockIds
     * @return Collection<string, int> keyed by stock id
     */
    public function blockedQuantities(string $referenceType, string $referenceId, array $stockIds): Collection;

    /**
     * What quantities of items are worth at the average cost of their goods on hand in a location,
     * 0 for an item that has none there. The average is applied to the whole quantity, then rounded
     * down once: a base unit alone may be worth less than a minor unit.
     *
     * @param  array<string, int>  $quantities  in the item's base unit, keyed by item id
     * @return array<string, int> minor units of the currency, keyed by item id
     */
    public function averageCosts(string $locationId, string $currencyCode, array $quantities): array;

    /**
     * Reads the goods on hand of items, blocked ones included, and holds them until the caller's
     * transaction ends: nothing takes, blocks or adjusts them meanwhile. Goods may still enter,
     * which an adjustment notices through its `expected_quantity`.
     *
     * @param  array<string, list<string>>  $itemIdsByLocation  inventory ids
     * @return array<string, array<string, int>> base units by location id, then by item id; an item without goods is left out
     */
    public function lockOnHand(array $itemIdsByLocation): array;
}
