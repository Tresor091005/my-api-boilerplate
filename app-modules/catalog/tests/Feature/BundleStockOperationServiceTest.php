<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Lahatre\Billing\Exceptions\FeatureUnavailableException;
use Lahatre\Billing\Models\PlanVersionFeature;
use Lahatre\Catalog\Data\BundleData;
use Lahatre\Catalog\Data\BundleItemData;
use Lahatre\Catalog\Data\BundleItemQuantityData;
use Lahatre\Catalog\Data\BundleStockOperationData;
use Lahatre\Catalog\Data\StockTransferData;
use Lahatre\Catalog\Enums\BundleStockOperationStatus;
use Lahatre\Catalog\Enums\BundleStockOperationType;
use Lahatre\Catalog\Enums\CatalogItemType;
use Lahatre\Catalog\Exceptions\BundleException;
use Lahatre\Catalog\Models\Bundle;
use Lahatre\Catalog\Models\BundleItem;
use Lahatre\Catalog\Models\BundleStockOperation;
use Lahatre\Catalog\Models\CatalogItem;
use Lahatre\Catalog\Models\Product;
use Lahatre\Catalog\Models\ProductVariant;
use Lahatre\Catalog\Models\StockLocation;
use Lahatre\Catalog\Models\StockTransfer;
use Lahatre\Catalog\Services\BundleService;
use Lahatre\Catalog\Services\BundleStockOperationService;
use Lahatre\Catalog\Services\StockTransferService;
use Lahatre\Catalog\Tests\Concerns\InteractsWithCatalogTenantContext;
use Lahatre\Inventory\Contracts\InventoryInterface;
use Lahatre\Inventory\Enums\DeductionStrategy;
use Lahatre\Inventory\Enums\TransactionType;
use Lahatre\Inventory\Models\InventoryItem;
use Lahatre\Inventory\Models\InventoryLocation;
use Lahatre\Inventory\Models\InventoryMovement;
use Lahatre\Inventory\Models\InventoryStock;
use Lahatre\Inventory\Models\InventoryTransaction;
use Lahatre\Inventory\Services\CostBreakdown;
use Lahatre\Master\Models\Currency;
use Lahatre\Master\Models\Unit;
use Lahatre\Master\Models\UnitGroup;
use Lahatre\Organization\Models\Organization;

uses(RefreshDatabase::class, InteractsWithCatalogTenantContext::class);

beforeEach(function (): void {
    $this->initializeCatalogTenantContext();
    $this->bundleService = app(BundleService::class);
    $this->operationService = app(BundleStockOperationService::class);
    $this->unitGroup = UnitGroup::factory()->create(['organization_id' => null]);
    $this->unit = Unit::factory()->create([
        'organization_id' => null,
        'group_id'        => $this->unitGroup->id,
        'ratio'           => 1,
    ]);
    $this->currency = Currency::query()->firstOrCreate(
        ['code' => 'XOF'],
        [
            'symbol'    => 'F',
            'precision' => 0,
        ],
    );
    $this->stockLocation = StockLocation::factory()->create([
        'organization_id' => $this->organizationId,
    ]);
    app(InventoryInterface::class)->createLocation($this->stockLocation);
    $this->location = $this->stockLocation->inventoryLocation()->firstOrFail();
    $product = Product::factory()->create(['organization_id' => $this->organizationId]);
    $this->variants = collect(range(1, 3))->map(
        fn (int $index): ProductVariant => createCatalogProductVariant([
            'organization_id' => $this->organizationId,
            'product_id'      => $product->id,
        ], [
            'organization_id' => $this->organizationId,
            'unit_group_id'   => $this->unitGroup->id,
            'sku'             => "STOCK-BUNDLE-{$index}",
        ])
    );

    foreach ($this->variants as $variant) {
        app(InventoryInterface::class)->createItem(
            CatalogItem::query()->findOrFail($variant->id),
        );
    }

    $this->track = fn (ProductVariant $variant, bool $isTracked): InventoryItem => app(InventoryInterface::class)
        ->updateItem(CatalogItem::query()->findOrFail($variant->id), ['stock_tracking_enabled' => $isTracked]);
    $this->operate = function (Bundle $bundle, BundleStockOperationType $type, int $quantity, ?StockLocation $at = null): BundleStockOperation {
        $draft = $this->operationService->create($bundle, BundleStockOperationData::fromArray([
            'type'        => $type->value,
            'quantity'    => $quantity,
            'location_id' => ($at ?? $this->stockLocation)->id,
            'components'  => everyComponent($bundle),
        ]));

        return $this->operationService->complete($bundle, $draft->id);
    };
    $this->lot = fn (ProductVariant $variant, int $quantity, array $parts): InventoryStock => InventoryStock::factory()->create([
        'organization_id' => $this->organizationId,
        'item_id'         => inventoryItemOf($variant)->id,
        'location_id'     => $this->location->id,
        'unit_cost'       => intdiv(CostBreakdown::cost($parts), $quantity),
        'cost_breakdown'  => $parts,
        'quantity'        => $quantity,
        'remaining'       => $quantity,
        'currency_code'   => $this->currency->code,
        'base_unit_code'  => $this->unit->code,
    ]);
});

it('prevents operations from referencing a location in another organization', function (): void {
    $bundle = createBundle($this->bundleService, $this->variants, $this->unit);
    $otherOrganization = Organization::factory()->create();
    $foreignLocation = StockLocation::factory()->create([
        'organization_id' => $otherOrganization->id,
    ]);

    expect(fn (): BundleStockOperation => BundleStockOperation::factory()->create([
        'organization_id' => $this->organizationId,
        'bundle_id'       => $bundle->id,
        'location_id'     => $foreignLocation->id,
    ]))->toThrow(QueryException::class);
});

it('prevents operations from using an inactive stock location', function (): void {
    $bundle = createBundle($this->bundleService, $this->variants, $this->unit);
    $this->location->update(['is_active' => false]);

    expect(fn (): BundleStockOperation => $this->operationService->create(
        $bundle,
        BundleStockOperationData::fromArray([
            'type'        => BundleStockOperationType::Attach->value,
            'quantity'    => 1,
            'location_id' => $this->stockLocation->id,
            'components'  => $bundle->items->map(fn (BundleItem $item): array => [
                'bundle_item_id' => $item->id,
            ])->all(),
        ]),
    ))->toThrow(BundleException::class);
});

it('attaches component stock into bundle stock and records the operation', function (): void {
    $bundle = createBundle($this->bundleService, $this->variants, $this->unit);
    /** @var Collection<int, BundleItem> $bundleItems */
    $bundleItems = $bundle->items()->orderBy('created_at')->get();

    createStock($this->variants[0], 8, 5_000, $this->organizationId, $this->location, $this->currency, $this->unit);
    createStock($this->variants[1], 10, 5_000, $this->organizationId, $this->location, $this->currency, $this->unit);
    createStock($this->variants[2], 2, 5_000, $this->organizationId, $this->location, $this->currency, $this->unit);

    $operation = $this->operationService->create(
        $bundle,
        BundleStockOperationData::fromArray([
            'type'        => BundleStockOperationType::Attach->value,
            'quantity'    => 2,
            'location_id' => $this->stockLocation->id,
            'components'  => $bundleItems->map(fn (BundleItem $item): array => [
                'bundle_item_id' => $item->id,
            ])->all(),
        ]),
    );

    expect($operation->status)->toBe(BundleStockOperationStatus::Draft);

    $completed = $this->operationService->complete($bundle, $operation->id);
    /** @var Collection<int, InventoryStock> $bundleStocks */
    $bundleStocks = bundleStock($bundle, $this->organizationId, $this->location);

    expect($completed->status)->toBe(BundleStockOperationStatus::Completed)
        ->and($completed->out_transaction_id)->not->toBeNull()
        ->and($completed->in_transaction_id)->not->toBeNull()
        ->and(stockFor($this->variants[0], $this->organizationId, $this->location)->sum('remaining'))->toBe(0)
        ->and(stockFor($this->variants[1], $this->organizationId, $this->location)->sum('remaining'))->toBe(0)
        ->and(stockFor($this->variants[2], $this->organizationId, $this->location)->sum('remaining'))->toBe(0)
        ->and($bundleStocks->sum('remaining'))->toBe(2)
        ->and($bundleStocks->sum(fn (InventoryStock $stock): int => $stock->unit_cost * $stock->remaining))
        ->toBe(100_000);
});

it('assembles an expirable bundle once its date is given or said to be unknown', function (): void {
    $bundle = createBundle($this->bundleService, $this->variants, $this->unit);
    inventoryItemOf($bundle)->update(['is_expirable' => true]);
    createStock($this->variants[0], 4, 5_000, $this->organizationId, $this->location, $this->currency, $this->unit);
    createStock($this->variants[1], 5, 5_000, $this->organizationId, $this->location, $this->currency, $this->unit);
    createStock($this->variants[2], 1, 5_000, $this->organizationId, $this->location, $this->currency, $this->unit);
    $attach = fn (array $expiration): BundleStockOperation => $this->operationService->create($bundle, BundleStockOperationData::fromArray([
        'type'        => BundleStockOperationType::Attach->value,
        'quantity'    => 1,
        'location_id' => $this->stockLocation->id,
        'components'  => everyComponent($bundle),
    ] + $expiration));

    expect(fn (): BundleStockOperation => $attach([]))->toThrow(ValidationException::class, 'expiration date is required');

    $this->operationService->complete($bundle, $attach(['expiration_unknown' => true])->id);

    expect(bundleStock($bundle, $this->organizationId, $this->location)->sole()->expiration_date)->toBeNull();
});

it('takes bundles apart into their components, each at its own cost', function (): void {
    $bundle = createBundle($this->bundleService, $this->variants, $this->unit);
    /** @var Collection<int, BundleItem> $bundleItems */
    $bundleItems = $bundle->items()->orderBy('created_at')->get();

    createStock($this->variants[0], 8, 5_000, $this->organizationId, $this->location, $this->currency, $this->unit);
    createStock($this->variants[1], 10, 1_000, $this->organizationId, $this->location, $this->currency, $this->unit);
    createStock($this->variants[2], 2, 20_000, $this->organizationId, $this->location, $this->currency, $this->unit);

    $attach = $this->operationService->create(
        $bundle,
        BundleStockOperationData::fromArray([
            'type'        => BundleStockOperationType::Attach->value,
            'quantity'    => 2,
            'location_id' => $this->stockLocation->id,
            'components'  => $bundleItems->map(fn (BundleItem $item): array => [
                'bundle_item_id' => $item->id,
            ])->all(),
        ]),
    );
    $this->operationService->complete($bundle, $attach->id);

    $detach = $this->operationService->create(
        $bundle,
        BundleStockOperationData::fromArray([
            'type'        => BundleStockOperationType::Detach->value,
            'quantity'    => 1,
            'location_id' => $this->stockLocation->id,
            'components'  => $bundleItems->map(fn (BundleItem $item): array => [
                'bundle_item_id' => $item->id,
            ])->all(),
        ]),
    );
    $completed = $this->operationService->complete($bundle, $detach->id);

    expect($completed->status)->toBe(BundleStockOperationStatus::Completed)
        ->and(bundleStock($bundle, $this->organizationId, $this->location)->sum('remaining'))->toBe(1)
        ->and(stockFor($this->variants[0], $this->organizationId, $this->location)->sum('remaining'))->toBe(4)
        ->and(stockFor($this->variants[1], $this->organizationId, $this->location)->sum('remaining'))->toBe(5)
        ->and(stockFor($this->variants[2], $this->organizationId, $this->location)->sum('remaining'))->toBe(1)
        ->and(stockFor($this->variants[0], $this->organizationId, $this->location)->last()->getAttribute('unit_cost'))->toBe(5_000)
        ->and(stockFor($this->variants[1], $this->organizationId, $this->location)->last()->getAttribute('unit_cost'))->toBe(1_000)
        ->and(stockFor($this->variants[2], $this->organizationId, $this->location)->last()->getAttribute('unit_cost'))->toBe(20_000);
});

it('gives each component back what it cost at the assembly, whatever left in between', function (): void {
    [$yoghurt, $sugar] = $this->variants;
    $bundle = bundleOf($this->bundleService, $this->unit, [[$yoghurt, 2], [$sugar, 1]]);
    // the 10 yoghurts come from two lots
    ($this->lot)($yoghurt, 6, purchaseCost(503, 28, 70));
    ($this->lot)($yoghurt, 4, purchaseCost(300, 18, 45));
    ($this->lot)($sugar, 5, purchaseCost(52));

    ($this->operate)($bundle, BundleStockOperationType::Attach, 5);

    $lot = bundleStock($bundle, $this->organizationId, $this->location)->sole();
    expect($lot->only(['total_cost', 'unit_cost']))->toBe(['total_cost' => 1016, 'unit_cost' => 203])
        ->and($lot->cost_breakdown)->toEqual([
            ['item_id' => inventoryItemOf($yoghurt)->id, 'quantity' => 2, 'parts' => purchaseCost(803, 46, 115)],
            ['item_id' => inventoryItemOf($sugar)->id, 'quantity' => 1, 'parts' => purchaseCost(52)],
        ]);

    app(InventoryInterface::class)->recordTransaction([
        'idempotency_key'  => 'sale-1',
        'reference_type'   => 'sale_sale',
        'reference_id'     => $bundle->id,
        'transaction_type' => TransactionType::Out,
        'movements'        => [['item_id' => $lot->item_id, 'location_id' => $this->location->id, 'type' => 'out', 'quantity' => 1, 'unit_code' => 'bundle']],
    ]);
    $before = $lot->refresh()->on_hand_cost;
    ($this->operate)($bundle, BundleStockOperationType::Detach, 2);

    $yoghurts = stockFor($yoghurt, $this->organizationId, $this->location)->last();
    $sugars = stockFor($sugar, $this->organizationId, $this->location)->last();
    expect($yoghurts->only(['quantity', 'total_cost']))->toBe(['quantity' => 4, 'total_cost' => 385])
        ->and($yoghurts->cost_breakdown)->toEqual(purchaseCost(321, 18, 46))
        ->and($sugars->only(['quantity', 'total_cost']))->toBe(['quantity' => 2, 'total_cost' => 21])
        ->and($before - $lot->refresh()->on_hand_cost)->toBe(385 + 21);
});

it('adds up what each lot of bundles gives back, even moved to another location', function (bool $isMoved): void {
    [$yoghurt, $sugar] = $this->variants;
    $bundle = bundleOf($this->bundleService, $this->unit, [[$yoghurt, 2], [$sugar, 1]]);
    foreach ([[1_000, 50], [1_200, 60]] as [$yoghurts, $sugars]) {
        ($this->lot)($yoghurt, 10, purchaseCost($yoghurts));
        ($this->lot)($sugar, 5, purchaseCost($sugars));
        ($this->operate)($bundle, BundleStockOperationType::Attach, 5);
        $this->travel(1)->minutes();
    }

    $location = $this->stockLocation;
    if ($isMoved) {
        $location = StockLocation::factory()->create(['organization_id' => $this->organizationId]);
        app(InventoryInterface::class)->createLocation($location);
        app(InventoryInterface::class)->recordTransaction([
            'idempotency_key'  => 'transfer-1',
            'reference_type'   => 'catalog_stock_transfer',
            'reference_id'     => $bundle->id,
            'transaction_type' => TransactionType::Transfer,
            'movements'        => [[
                'item_id'        => inventoryItemOf($bundle)->id,
                'location_id'    => $this->location->id,
                'to_location_id' => $location->inventoryLocation()->firstOrFail()->id,
                'quantity'       => 10,
                'unit_code'      => 'bundle',
            ]],
        ]);
    }

    ($this->operate)($bundle, BundleStockOperationType::Detach, 7, $location);

    // 10 yoghurts at 100 and 4 at 120; 5 sachets at 10 and 2 at 12
    $inventoryLocation = $location->inventoryLocation()->firstOrFail();
    expect(stockFor($yoghurt, $this->organizationId, $inventoryLocation)->last()->only(['quantity', 'total_cost']))->toBe(['quantity' => 14, 'total_cost' => 1_480])
        ->and(stockFor($sugar, $this->organizationId, $inventoryLocation)->last()->only(['quantity', 'total_cost']))->toBe(['quantity' => 7, 'total_cost' => 74]);
})->with(['where they were assembled' => false, 'after a transfer' => true]);

it('moves only the tracked components, whose cost is that of the bundle', function (): void {
    [$yoghurt, $ribbon] = $this->variants;
    ($this->track)($ribbon, false);
    $bundle = bundleOf($this->bundleService, $this->unit, [[$yoghurt, 2], [$ribbon, 1]]);
    ($this->lot)($yoghurt, 4, purchaseCost(401));

    $assembly = ($this->operate)($bundle, BundleStockOperationType::Attach, 2);

    expect(InventoryMovement::query()->where('transaction_id', $assembly->out_transaction_id)->count())->toBe(1)
        ->and(bundleStock($bundle, $this->organizationId, $this->location)->sole()->total_cost)->toBe(401);

    ($this->operate)($bundle, BundleStockOperationType::Detach, 2);

    expect(stockFor($yoghurt, $this->organizationId, $this->location)->last()->only(['quantity', 'total_cost']))->toBe(['quantity' => 4, 'total_cost' => 401])
        ->and(stockFor($ribbon, $this->organizationId, $this->location))->toHaveCount(0);
});

it('refuses to assemble a bundle none of whose components is tracked', function (): void {
    $bundle = bundleOf($this->bundleService, $this->unit, [[$this->variants[0], 2], [$this->variants[1], 1]]);
    ($this->track)($this->variants[0], false);
    ($this->track)($this->variants[1], false);

    try {
        ($this->operate)($bundle, BundleStockOperationType::Attach, 1);
        $this->fail('The assembly should have been refused.');
    } catch (BundleException $exception) {
        expect($exception->context()['errors'])->toBe([['code' => 'no_component_tracked', 'context' => ['bundle_id' => $bundle->id]]]);
    }
});

it('follows the tracking of today for the quantities and the assembly for the costs', function (?array $ribbonsHere, int $cost): void {
    [$yoghurt, $ribbon, $sugar] = $this->variants;
    ($this->track)($ribbon, false);
    $bundle = bundleOf($this->bundleService, $this->unit, [[$yoghurt, 2], [$ribbon, 1], [$sugar, 1]]);
    ($this->lot)($yoghurt, 4, purchaseCost(400));
    ($this->lot)($sugar, 2, purchaseCost(25));
    ($this->operate)($bundle, BundleStockOperationType::Attach, 2);

    ($this->track)($yoghurt, false);
    ($this->track)($ribbon, true);
    if ($ribbonsHere !== null) {
        ($this->lot)($ribbon, ...$ribbonsHere);
    }
    ($this->operate)($bundle, BundleStockOperationType::Detach, 2);

    expect(bundleStock($bundle, $this->organizationId, $this->location)->sole()->on_hand_cost)->toBe(0)
        // the yoghurts are no longer counted: their 400 left with the bundles
        ->and(stockFor($yoghurt, $this->organizationId, $this->location)->sum('on_hand_cost'))->toBe(0)
        ->and(stockFor($sugar, $this->organizationId, $this->location)->last()->total_cost)->toBe(25);
    $ribbons = stockFor($ribbon, $this->organizationId, $this->location)->last();
    expect($ribbons->quantity)->toBe(2)
        ->and($ribbons->total_cost)->toBe($cost)
        ->and($ribbons->cost_breakdown)->toEqual([['family' => 'base', 'amount' => $cost]]);
})->with([
    // 10 ribbons for 75: 7.5 each, so 15 for 2, not twice 7
    'ribbons in stock here' => [[10, [['family' => 'base', 'amount' => 75]]], 15],
    'no ribbon here'        => [null, 0],
]);

it('adds up lots that know a component, do not know it yet, or know none', function (): void {
    [$yoghurt, $ribbon] = $this->variants;
    ($this->track)($ribbon, false);
    $bundle = bundleOf($this->bundleService, $this->unit, [[$yoghurt, 2], [$ribbon, 1]]);
    ($this->lot)($yoghurt, 4, purchaseCost(401));
    ($this->operate)($bundle, BundleStockOperationType::Attach, 2);
    ($this->track)($ribbon, true);
    ($this->lot)($yoghurt, 2, purchaseCost(240));
    ($this->lot)($ribbon, 1, purchaseCost(9));
    ($this->operate)($bundle, BundleStockOperationType::Attach, 1);
    createStockForInventoryItem(inventoryItemOf($bundle)->id, 1, 300, $this->organizationId, $this->location, $this->currency, $this->unit);
    // what they are worth here: 150 a yoghurt, 7.5 a ribbon
    ($this->lot)($yoghurt, 10, purchaseCost(1_500));
    ($this->lot)($ribbon, 10, purchaseCost(75));
    $this->travel(1)->minutes();

    ($this->operate)($bundle, BundleStockOperationType::Detach, 4);

    // yoghurts: 401 and 240 kept, 293 of the 300 found; ribbons: 9 kept, 15 for the 2 unknown, the other 7
    expect(stockFor($yoghurt, $this->organizationId, $this->location)->last()->only(['quantity', 'total_cost']))->toBe(['quantity' => 8, 'total_cost' => 401 + 240 + 293])
        ->and(stockFor($ribbon, $this->organizationId, $this->location)->last()->only(['quantity', 'total_cost']))->toBe(['quantity' => 4, 'total_cost' => 9 + 15 + 7])
        ->and(bundleStock($bundle, $this->organizationId, $this->location)->sum('on_hand_cost'))->toBe(0);
});

it('asks nothing about a component whose stock is not counted', function (): void {
    [$yoghurt, $ribbon] = $this->variants;
    ($this->track)($ribbon, false);
    inventoryItemOf($ribbon)->update(['is_expirable' => true, 'deduction_strategy' => DeductionStrategy::Manual]);
    $bundle = bundleOf($this->bundleService, $this->unit, [[$yoghurt, 2], [$ribbon, 1]]);
    ($this->lot)($yoghurt, 2, purchaseCost(200));

    // neither the lots of a manual item, nor the date of one that expires
    ($this->operate)($bundle, BundleStockOperationType::Attach, 1);
    ($this->operate)($bundle, BundleStockOperationType::Detach, 1);

    $draft = $this->operationService->create($bundle, BundleStockOperationData::fromArray([
        'type'        => BundleStockOperationType::Attach->value,
        'quantity'    => 1,
        'location_id' => $this->stockLocation->id,
        'components'  => $bundle->items()->pluck('id', 'item_id')->map(fn (string $id, string $itemId): array => [
            'bundle_item_id' => $id,
            'stock_ids'      => $itemId === $ribbon->id ? [(string) Str::uuid7()] : [],
        ])->values()->all(),
    ]));

    expect($this->operationService->complete($bundle, $draft->id)->status)->toBe(BundleStockOperationStatus::Completed);
});

it('reads the tracking of the components when the operation is completed, not when it is drafted', function (): void {
    [$yoghurt, $sugar] = $this->variants;
    $bundle = bundleOf($this->bundleService, $this->unit, [[$yoghurt, 2], [$sugar, 1]]);
    ($this->lot)($yoghurt, 2, purchaseCost(200));
    $draft = $this->operationService->create($bundle, BundleStockOperationData::fromArray([
        'type'        => BundleStockOperationType::Attach->value,
        'quantity'    => 1,
        'location_id' => $this->stockLocation->id,
        'components'  => everyComponent($bundle),
    ]));

    ($this->track)($sugar, false);
    $this->operationService->complete($bundle, $draft->id);

    expect(bundleStock($bundle, $this->organizationId, $this->location)->sole()->cost_breakdown)->toEqual([
        ['item_id' => inventoryItemOf($yoghurt)->id, 'quantity' => 2, 'parts' => purchaseCost(200)],
    ]);
});

it('takes bundles apart even when no component is tracked any more', function (): void {
    [$yoghurt, $sugar] = $this->variants;
    $bundle = bundleOf($this->bundleService, $this->unit, [[$yoghurt, 2], [$sugar, 1]]);
    ($this->lot)($yoghurt, 2, purchaseCost(200));
    ($this->lot)($sugar, 1, purchaseCost(10));
    ($this->operate)($bundle, BundleStockOperationType::Attach, 1);
    ($this->track)($yoghurt, false);
    ($this->track)($sugar, false);

    $operation = ($this->operate)($bundle, BundleStockOperationType::Detach, 1);

    expect($operation->status)->toBe(BundleStockOperationStatus::Completed)
        ->and($operation->out_transaction_id)->not->toBeNull()
        ->and($operation->in_transaction_id)->toBeNull()
        ->and((int) InventoryStock::query()->sum('on_hand'))->toBe(0);
});

it('shares the cost of bundles found by a count by what each component is worth here', function (int $yoghurtsHere, int $sugarsHere, array $costs): void {
    [$yoghurt, $sugar] = $this->variants;
    $bundle = bundleOf($this->bundleService, $this->unit, [[$yoghurt, 2], [$sugar, 1]]);
    $bundleItemId = inventoryItemOf($bundle)->id;
    createStockForInventoryItem($bundleItemId, 3, 200, $this->organizationId, $this->location, $this->currency, $this->unit);
    foreach ([[$yoghurt, $yoghurtsHere], [$sugar, $sugarsHere]] as [$variant, $unitCost]) {
        if ($unitCost > 0) {
            ($this->lot)($variant, 10, purchaseCost($unitCost * 10));
        }
    }

    ($this->operate)($bundle, BundleStockOperationType::Detach, 3);

    expect(stockFor($yoghurt, $this->organizationId, $this->location)->last()->only(['quantity', 'total_cost']))->toBe(['quantity' => 6, 'total_cost' => $costs[0]])
        ->and(stockFor($sugar, $this->organizationId, $this->location)->last()->only(['quantity', 'total_cost']))->toBe(['quantity' => 3, 'total_cost' => $costs[1]]);
})->with([
    'both in stock here' => [110, 12, [568, 32]],
    'only the yoghurts'  => [110, 0, [600, 0]],
    'neither'            => [0, 0, [300, 300]],
]);

it('weighs goods counted in small units by their worth, not by their number', function (): void {
    [$flour, $sachet] = $this->variants;
    // 500 g of flour, in milligrams
    $bundle = bundleOf($this->bundleService, $this->unit, [[$flour, 500_000], [$sachet, 1]]);
    $bundleItemId = inventoryItemOf($bundle)->id;
    createStockForInventoryItem($bundleItemId, 1, 1_024, $this->organizationId, $this->location, $this->currency, $this->unit);
    ($this->lot)($flour, 1_000_000, purchaseCost(1_000));
    ($this->lot)($sachet, 10, purchaseCost(120));

    ($this->operate)($bundle, BundleStockOperationType::Detach, 1);

    // worth 500 and 12 here
    expect(stockFor($flour, $this->organizationId, $this->location)->last()->total_cost)->toBe(1_000)
        ->and(stockFor($sachet, $this->organizationId, $this->location)->last()->total_cost)->toBe(24);
});

it('does not duplicate stock when completing an operation twice', function (): void {
    $bundle = createBundle($this->bundleService, $this->variants, $this->unit);
    /** @var Collection<int, BundleItem> $bundleItems */
    $bundleItems = $bundle->items()->orderBy('created_at')->get();
    foreach ($this->variants as $index => $variant) {
        createStock($variant, [4, 5, 1][$index], 1_000, $this->organizationId, $this->location, $this->currency, $this->unit);
    }

    $operation = $this->operationService->create(
        $bundle,
        BundleStockOperationData::fromArray([
            'type'        => BundleStockOperationType::Attach->value,
            'quantity'    => 1,
            'location_id' => $this->stockLocation->id,
            'components'  => $bundleItems->map(fn (BundleItem $item): array => [
                'bundle_item_id' => $item->id,
            ])->all(),
        ]),
    );

    $first = $this->operationService->complete($bundle, $operation->id);
    $second = $this->operationService->complete($bundle, $operation->id);

    expect($second->id)->toBe($first->id)
        ->and(bundleStock($bundle, $this->organizationId, $this->location)->sum('remaining'))->toBe(1)
        ->and(bundleStock($bundle, $this->organizationId, $this->location))->toHaveCount(1);
});

it('prevents composition changes while the bundle has active stock', function (): void {
    $bundle = createBundle($this->bundleService, $this->variants, $this->unit);
    /** @var BundleItem $bundleItem */
    $bundleItem = $bundle->items()->firstOrFail();
    /** @var CatalogItem $bundleCatalogItem */
    $bundleCatalogItem = $bundle->catalogItem()->firstOrFail();

    createStockForInventoryItem(
        $bundleCatalogItem->inventoryItem()->firstOrFail()->id,
        1,
        1_000,
        $this->organizationId,
        $this->location,
        $this->currency,
        $this->unit,
    );

    expect(fn () => $this->bundleService->addItems($bundle, collect([
        BundleItemData::fromArray([
            'item_type' => CatalogItemType::ProductVariant->value,
            'item_id'   => $this->variants[2]->id,
            'quantity'  => 1,
            'unit_code' => $this->unit->code,
        ]),
    ])))->toThrow(BundleException::class);

    expect(fn () => $this->bundleService->updateItem(
        $bundle,
        $bundleItem,
        BundleItemQuantityData::fromArray([
            'quantity'  => 2,
            'unit_code' => $this->unit->code,
        ]),
    ))->toThrow(BundleException::class);

    expect(fn () => $this->bundleService->removeItems($bundle, [$bundleItem->id]))
        ->toThrow(BundleException::class);
});

it('settles the composition with the first bundle sold, not with the ones taken apart', function (): void {
    [$yoghurt, $sugar, $milk] = $this->variants;
    $bundle = bundleOf($this->bundleService, $this->unit, [[$yoghurt, 2], [$sugar, 1]]);
    $setYoghurts = fn (int $quantity): BundleItem => $this->bundleService->updateItem(
        $bundle,
        $bundle->items()->where('item_id', $yoghurt->id)->firstOrFail(),
        BundleItemQuantityData::fromArray(['quantity' => $quantity, 'unit_code' => $this->unit->code]),
    );
    $sell = fn (string $key): InventoryTransaction => app(InventoryInterface::class)->recordTransaction([
        'idempotency_key'  => $key,
        'reference_type'   => 'sale_sale',
        'reference_id'     => (string) Str::uuid7(),
        'transaction_type' => TransactionType::Out,
        'movements'        => [['item_id' => inventoryItemOf($bundle)->id, 'location_id' => $this->location->id, 'type' => 'out', 'quantity' => 1, 'unit_code' => 'bundle']],
    ]);
    ($this->lot)($yoghurt, 50, purchaseCost(5_000));
    ($this->lot)($sugar, 50, purchaseCost(500));

    // a mistake is corrected by taking the bundles apart
    ($this->operate)($bundle, BundleStockOperationType::Attach, 2);
    ($this->operate)($bundle, BundleStockOperationType::Detach, 2);
    expect($setYoghurts(3)->quantity)->toBe(3);

    // a cancelled delivery brings its bundle back, which is taken apart too
    ($this->operate)($bundle, BundleStockOperationType::Attach, 1);
    $delivery = $sell('sale-1');
    expect(fn (): BundleItem => $setYoghurts(4))->toThrow(BundleException::class, 'already left the stock');
    app(InventoryInterface::class)->reverseTransaction($delivery->id);
    expect(fn (): BundleItem => $setYoghurts(4))->toThrow(BundleException::class, 'has active stock');
    ($this->operate)($bundle, BundleStockOperationType::Detach, 1);
    expect($setYoghurts(4)->quantity)->toBe(4);

    ($this->operate)($bundle, BundleStockOperationType::Attach, 1);
    $sell('sale-2');
    $refusal = 'already left the stock';
    expect(fn (): BundleItem => $setYoghurts(5))->toThrow(BundleException::class, $refusal)
        ->and(fn () => $this->bundleService->removeItems($bundle, [$bundle->items()->firstOrFail()->getKey()]))->toThrow(BundleException::class, $refusal)
        ->and(fn () => $this->bundleService->addItems($bundle, collect([BundleItemData::fromArray([
            'item_type' => CatalogItemType::ProductVariant->value, 'item_id' => $milk->id, 'quantity' => 1, 'unit_code' => $this->unit->code,
        ])])))->toThrow(BundleException::class, $refusal);
});

/** @param list<array{0: ProductVariant, 1: int}> $components each with its quantity in one bundle */
function bundleOf(BundleService $service, Unit $unit, array $components): Bundle
{
    return $service->create(BundleData::fromArray([
        'name'      => 'Breakfast',
        'is_active' => true,
        'items'     => array_map(fn (array $component): array => [
            'item_type' => CatalogItemType::ProductVariant->value,
            'item_id'   => $component[0]->id,
            'quantity'  => $component[1],
            'unit_code' => $unit->code,
        ], $components),
    ]));
}

/** @return list<array<string, mixed>> */
function purchaseCost(int $base, int $transport = 0, int $duty = 0): array
{
    return [
        ['family' => 'base', 'amount' => $base],
        ['family' => 'charge', 'code' => 'transport', 'amount' => $transport],
        ['family' => 'non_recoverable_tax', 'code' => 'duty', 'amount' => $duty],
    ];
}

function createBundle(BundleService $service, SupportCollection $variants, Unit $unit): Bundle
{
    return $service->create(BundleData::fromArray([
        'name'      => 'Assembly Bundle',
        'is_active' => true,
        'items'     => [
            [
                'item_type' => CatalogItemType::ProductVariant->value,
                'item_id'   => $variants[0]->id,
                'quantity'  => 4,
                'unit_code' => $unit->code,
            ],
            [
                'item_type' => CatalogItemType::ProductVariant->value,
                'item_id'   => $variants[1]->id,
                'quantity'  => 5,
                'unit_code' => $unit->code,
            ],
            [
                'item_type' => CatalogItemType::ProductVariant->value,
                'item_id'   => $variants[2]->id,
                'quantity'  => 1,
                'unit_code' => $unit->code,
            ],
        ],
    ]));
}

function createStock(
    ProductVariant $variant,
    int $quantity,
    int $unitCost,
    string $organizationId,
    InventoryLocation $location,
    Currency $currency,
    Unit $unit,
): InventoryStock {
    $catalogItem = CatalogItem::query()->findOrFail($variant->id);
    $inventoryItem = $catalogItem->inventoryItem()->firstOrFail();

    return createStockForInventoryItem(
        $inventoryItem->id,
        $quantity,
        $unitCost,
        $organizationId,
        $location,
        $currency,
        $unit,
    );
}

function createStockForInventoryItem(
    string $inventoryItemId,
    int $quantity,
    int $unitCost,
    string $organizationId,
    InventoryLocation $location,
    Currency $currency,
    Unit $unit,
): InventoryStock {
    return InventoryStock::factory()->create([
        'organization_id' => $organizationId,
        'item_id'         => $inventoryItemId,
        'location_id'     => $location->id,
        'unit_cost'       => $unitCost,
        'quantity'        => $quantity,
        'remaining'       => $quantity,
        'currency_code'   => $currency->code,
        'base_unit_code'  => $unit->code,
    ]);
}

/** @return Collection<int, InventoryStock> */
function stockFor(
    ProductVariant $variant,
    string $organizationId,
    InventoryLocation $location,
): Collection {
    /** @var CatalogItem $catalogItem */
    $catalogItem = CatalogItem::query()->findOrFail($variant->id);
    $inventoryItem = $catalogItem->inventoryItem()->firstOrFail();

    return InventoryStock::query()
        ->where('organization_id', $organizationId)
        ->where('item_id', $inventoryItem->id)
        ->where('location_id', $location->id)
        ->orderBy('created_at')
        ->orderBy('id')
        ->get();
}

/** @return list<array{bundle_item_id: string}> */
function everyComponent(Bundle $bundle): array
{
    return array_map(fn (string $id): array => ['bundle_item_id' => $id], array_values($bundle->items()->pluck('id')->all()));
}

function inventoryItemOf(Bundle|ProductVariant $model): InventoryItem
{
    /** @var InventoryItem */
    return CatalogItem::query()->findOrFail($model->id)->inventoryItem()->firstOrFail();
}

/** @return Collection<int, InventoryStock> */
function bundleStock(
    Bundle $bundle,
    string $organizationId,
    InventoryLocation $location,
): Collection {
    /** @var CatalogItem $catalogItem */
    $catalogItem = $bundle->catalogItem()->firstOrFail();
    $inventoryItem = $catalogItem->inventoryItem()->firstOrFail();

    return InventoryStock::query()
        ->where('organization_id', $organizationId)
        ->where('item_id', $inventoryItem->id)
        ->where('location_id', $location->id)
        ->orderBy('created_at')
        ->orderBy('id')
        ->get();
}

it('assembles bundles only on a plan that includes bundle assembly', function (): void {
    $bundle = createBundle($this->bundleService, $this->variants, $this->unit);
    $assemble = fn (): BundleStockOperation => $this->operationService->create($bundle, BundleStockOperationData::fromArray([
        'type'        => BundleStockOperationType::Attach->value,
        'quantity'    => 1,
        'location_id' => $this->stockLocation->id,
        'components'  => $bundle->items->map(fn (BundleItem $item): array => ['bundle_item_id' => $item->id])->all(),
    ]));
    $version = subscribeOrganizationTo($this->organizationId, []);

    expect($assemble)->toThrow(FeatureUnavailableException::class, __('billing::exceptions.feature_unavailable.not_in_plan'));

    $grant = PlanVersionFeature::factory()->create(['plan_version_id' => $version->id, 'feature_key' => 'catalog.bundle_assembly']);
    $draft = $assemble();
    $grant->forceDelete();

    expect($draft->bundle_id)->toBe($bundle->id)
        ->and(fn (): BundleStockOperation => $this->operationService->complete($bundle, $draft->id))
        ->toThrow(FeatureUnavailableException::class, __('billing::exceptions.feature_unavailable.not_in_plan'));
});

it('transfers bundles only on a plan that includes bundle assembly', function (): void {
    $bundle = createBundle($this->bundleService, $this->variants, $this->unit);
    $destination = StockLocation::factory()->create(['organization_id' => $this->organizationId]);
    app(InventoryInterface::class)->createLocation($destination);
    $transfer = fn (): StockTransfer => app(StockTransferService::class)->create(StockTransferData::fromArray([
        'source_location_id'      => $this->stockLocation->id,
        'destination_location_id' => $destination->id,
        'lines'                   => [['catalog_item_id' => $bundle->id, 'quantity' => 1, 'unit_code' => 'bundle', 'stock_ids' => []]],
    ]));
    $version = subscribeOrganizationTo($this->organizationId, ['catalog.stock_transfers' => ['allowance' => null]]);

    expect($transfer)->toThrow(FeatureUnavailableException::class, __('billing::exceptions.feature_unavailable.not_in_plan'));

    PlanVersionFeature::factory()->create(['plan_version_id' => $version->id, 'feature_key' => 'catalog.bundle_assembly']);

    expect($transfer()->lines->first()->catalog_item_id)->toBe($bundle->id);
});

it('leaves bundle stock to the plan unless asked for, and asks for assembly to track it', function (): void {
    $version = subscribeOrganizationTo($this->organizationId, []);
    $tracked = fn (Bundle $bundle): bool => CatalogItem::query()->findOrFail($bundle->id)->inventoryItem()->firstOrFail()->stock_tracking_enabled;
    $withInventory = fn (array $inventory): BundleData => BundleData::fromArray([
        'name'      => 'Tracked Bundle',
        'is_active' => true,
        'inventory' => $inventory,
        'items'     => $this->variants->take(2)->map(fn (ProductVariant $variant): array => [
            'item_type' => CatalogItemType::ProductVariant->value, 'item_id' => $variant->id, 'quantity' => 1, 'unit_code' => $this->unit->code,
        ])->all(),
    ]);
    $untracked = createBundle($this->bundleService, $this->variants, $this->unit);

    expect($tracked($untracked))->toBeFalse()
        ->and(fn (): Bundle => $this->bundleService->create($withInventory(['stock_tracking_enabled' => true])))
        ->toThrow(FeatureUnavailableException::class, __('billing::exceptions.feature_unavailable.not_in_plan'))
        ->and(fn (): Bundle => $this->bundleService->update($untracked, BundleData::fromArray(['inventory' => ['stock_tracking_enabled' => true]], missingFields: ['name', 'sku', 'is_active', 'items'])))
        ->toThrow(FeatureUnavailableException::class, __('billing::exceptions.feature_unavailable.not_in_plan'));

    PlanVersionFeature::factory()->create(['plan_version_id' => $version->id, 'feature_key' => 'catalog.bundle_assembly']);

    expect($tracked($this->bundleService->create($withInventory([]))))->toBeTrue()
        ->and($tracked($this->bundleService->create($withInventory(['stock_tracking_enabled' => false]))))->toBeFalse();

    // one tracked component is enough; without any, it could never be assembled
    ($this->track)($this->variants[0], false);
    expect($tracked($this->bundleService->create($withInventory([]))))->toBeTrue();
    ($this->track)($this->variants[1], false);
    expect($tracked($this->bundleService->create($withInventory([]))))->toBeFalse()
        ->and($tracked($this->bundleService->create($withInventory(['stock_tracking_enabled' => true]))))->toBeTrue();
});
