<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Lahatre\Billing\Exceptions\FeatureUnavailableException;
use Lahatre\Billing\Models\PlanVersionFeature;
use Lahatre\Catalog\Data\StockAdjustmentData;
use Lahatre\Catalog\Enums\StockAdjustmentMode;
use Lahatre\Catalog\Exceptions\StockAdjustmentException;
use Lahatre\Catalog\Http\Resources\StockAdjustmentLineResource;
use Lahatre\Catalog\Models\Bundle;
use Lahatre\Catalog\Models\CatalogItem;
use Lahatre\Catalog\Models\Product;
use Lahatre\Catalog\Models\StockAdjustment;
use Lahatre\Catalog\Models\StockAdjustmentLine;
use Lahatre\Catalog\Models\StockLocation;
use Lahatre\Catalog\Services\StockAdjustmentService;
use Lahatre\Catalog\Tests\Concerns\InteractsWithCatalogTenantContext;
use Lahatre\Inventory\Contracts\InventoryInterface;
use Lahatre\Inventory\Enums\TransactionType;
use Lahatre\Inventory\Exceptions\AdjustmentBelowBlockedException;
use Lahatre\Inventory\Models\InventoryStock;
use Lahatre\Inventory\Models\InventoryTransaction;
use Lahatre\Master\Models\Currency;
use Lahatre\Master\Models\Unit;
use Lahatre\Master\Models\UnitGroup;
use Lahatre\Master\Support\UnitCache;
use Lahatre\ResponseSelection\Testing\RendersApiResources;

uses(RefreshDatabase::class, InteractsWithCatalogTenantContext::class, RendersApiResources::class);

beforeEach(function (): void {
    $this->initializeCatalogTenantContext();
    $this->service = app(StockAdjustmentService::class);
    $this->inventory = app(InventoryInterface::class);
    $this->group = UnitGroup::factory()->create(['organization_id' => null]);
    $this->gram = Unit::factory()->create(['organization_id' => null, 'group_id' => $this->group->id, 'ratio' => 1]);
    $this->kilo = Unit::factory()->create(['organization_id' => null, 'group_id' => $this->group->id, 'ratio' => 1000]);
    app(UnitCache::class)->rewarmUnits();
    Currency::query()->firstOrCreate(['code' => 'XOF'], ['symbol' => 'F', 'precision' => 0]);

    $this->newLocation = function (string $name): StockLocation {
        $location = StockLocation::factory()->create(['organization_id' => $this->organizationId, 'name' => $name]);
        $this->inventory->createLocation($location);

        return $location;
    };
    $this->newItem = function (string $sku, array $configuration = []): CatalogItem {
        $variant = createCatalogProductVariant(
            ['organization_id' => $this->organizationId, 'product_id' => Product::factory()->create(['organization_id' => $this->organizationId])->id],
            ['organization_id' => $this->organizationId, 'unit_group_id' => $this->group->id, 'sku' => $sku],
        );
        $catalogItem = CatalogItem::query()->findOrFail($variant->id);
        $this->inventory->createItem($catalogItem)->update($configuration);

        return $catalogItem;
    };
    $this->stock = fn (CatalogItem $item, StockLocation $location, int $quantity, int $totalCost, int $daysAgo = 1): InventoryStock => InventoryStock::factory()->create([
        'organization_id' => $this->organizationId,
        'item_id'         => $item->inventoryItem()->firstOrFail()->id,
        'location_id'     => $location->inventoryLocation()->firstOrFail()->id,
        'quantity'        => $quantity,
        'remaining'       => $quantity,
        'unit_cost'       => intdiv($totalCost, $quantity),
        'total_cost'      => $totalCost,
        'currency_code'   => 'XOF',
        'base_unit_code'  => $this->gram->code,
        'created_at'      => now()->subDays($daysAgo),
    ]);
    $this->onHand = fn (CatalogItem $item, StockLocation $location): int => (int) InventoryStock::query()
        ->where('item_id', $item->inventoryItem()->firstOrFail()->id)
        ->where('location_id', $location->inventoryLocation()->firstOrFail()->id)
        ->sum('on_hand');

    $this->shop = ($this->newLocation)('Shop');
    $this->rice = ($this->newItem)('RICE');

    $this->line = fn (array $line = []): array => $line + [
        'stock_location_id' => $this->shop->id,
        'catalog_item_id'   => $this->rice->id,
        'unit_code'         => $this->gram->code,
    ];
    $this->adjust = fn (StockAdjustmentMode $mode, array $lines): StockAdjustment => $this->service->create(StockAdjustmentData::fromArray([
        'mode'   => $mode->value,
        'reason' => 'Jean took some for personal use',
        'lines'  => array_map($this->line, $lines),
    ]));
    $this->refusals = function (StockAdjustmentMode $mode, array $lines): array {
        try {
            ($this->adjust)($mode, $lines);
        } catch (StockAdjustmentException $exception) {
            return $exception->context()['errors'];
        }

        return [];
    };
});

it('sets the counted quantities of several items and locations as one inventory transaction', function (): void {
    $depot = ($this->newLocation)('Depot');
    $beans = ($this->newItem)('BEANS');
    ($this->stock)($this->rice, $this->shop, 10, 1001);
    ($this->stock)($this->rice, $depot, 4, 800);
    ($this->stock)($beans, $depot, 5, 500);

    $adjustment = ($this->adjust)(StockAdjustmentMode::Absolute, [
        ['quantity' => 7, 'expected_quantity' => 10],
        ['quantity' => 6, 'expected_quantity' => 4, 'stock_location_id' => $depot->id],
        ['quantity' => 0, 'expected_quantity' => 5, 'stock_location_id' => $depot->id, 'catalog_item_id' => $beans->id],
    ]);

    expect(($this->onHand)($this->rice, $this->shop))->toBe(7)
        ->and(($this->onHand)($this->rice, $depot))->toBe(6)
        ->and(($this->onHand)($beans, $depot))->toBe(0)
        ->and($adjustment->reason)->toBe('Jean took some for personal use')
        // 3 of 10 worth 1001 leave with 300, 2 enter at 200 each, 5 leave with everything
        ->and($adjustment->lines()->get()->map->only(['position', 'quantity_before', 'quantity_after', 'cost', 'currency_code'])->all())->toBe([
            ['position' => 0, 'quantity_before' => 10, 'quantity_after' => 7, 'cost' => -300, 'currency_code' => 'XOF'],
            ['position' => 1, 'quantity_before' => 4, 'quantity_after' => 6, 'cost' => 400, 'currency_code' => 'XOF'],
            ['position' => 2, 'quantity_before' => 5, 'quantity_after' => 0, 'cost' => -500, 'currency_code' => 'XOF'],
        ]);

    $transaction = InventoryTransaction::query()->sole();
    expect($adjustment->inventory_transaction_id)->toBe($transaction->id)
        ->and($transaction->only(['transaction_type', 'reference_type', 'reference_id']))->toBe([
            'transaction_type' => TransactionType::Adjustment, 'reference_type' => 'catalog_stock_adjustment', 'reference_id' => $adjustment->id,
        ]);
});

it('adds and takes the differences given, whatever is on hand', function (): void {
    $depot = ($this->newLocation)('Depot');
    ($this->stock)($this->rice, $this->shop, 10, 1000);
    ($this->stock)($this->rice, $depot, 8, 800);

    $adjustment = ($this->adjust)(StockAdjustmentMode::Relative, [
        ['quantity' => 5],
        ['quantity' => -3, 'stock_location_id' => $depot->id],
    ]);

    expect(($this->onHand)($this->rice, $this->shop))->toBe(15)
        ->and(($this->onHand)($this->rice, $depot))->toBe(5)
        ->and($adjustment->lines()->get()->map->only(['quantity_before', 'quantity_after', 'cost'])->all())->toBe([
            ['quantity_before' => 10, 'quantity_after' => 15, 'cost' => 500],
            ['quantity_before' => 8, 'quantity_after' => 5, 'cost' => -300],
        ]);
});

it('takes the cost of the goods found where there were none', function (): void {
    $adjustment = ($this->adjust)(StockAdjustmentMode::Relative, [['quantity' => 4, 'total_cost' => '1000']]);

    expect($adjustment->lines()->sole()->only(['quantity_before', 'quantity_after', 'cost']))->toBe(['quantity_before' => 0, 'quantity_after' => 4, 'cost' => 1000])
        ->and(InventoryStock::query()->sole()->on_hand_cost)->toBe(1000);
});

it('keeps a line that changes nothing and records no movement for it', function (): void {
    ($this->stock)($this->rice, $this->shop, 10, 1000);

    $adjustment = ($this->adjust)(StockAdjustmentMode::Absolute, [['quantity' => 10, 'expected_quantity' => 10]]);

    expect($adjustment->inventory_transaction_id)->toBeNull()
        ->and($adjustment->lines()->sole()->only(['quantity_before', 'quantity_after', 'cost']))->toBe(['quantity_before' => 10, 'quantity_after' => 10, 'cost' => 0])
        ->and(InventoryTransaction::query()->count())->toBe(0);
});

it('takes the goods out of the lots the user names', function (): void {
    ($this->stock)($this->rice, $this->shop, 5, 500, daysAgo: 9);
    $recent = ($this->stock)($this->rice, $this->shop, 5, 1000, daysAgo: 1);

    $adjustment = ($this->adjust)(StockAdjustmentMode::Relative, [['quantity' => -2, 'stock_ids' => [$recent->id]]]);

    expect($recent->refresh()->remaining)->toBe(3)
        ->and($adjustment->lines()->sole()->cost)->toBe(-400);
});

it('shows the quantities in the unit of the line, even when they are not whole in it', function (): void {
    ($this->stock)($this->rice, $this->shop, 1500, 3000);

    $adjustment = ($this->adjust)(StockAdjustmentMode::Relative, [['quantity' => 1, 'unit_code' => $this->kilo->code]]);

    expect(($this->onHand)($this->rice, $this->shop))->toBe(2500)
        ->and($this->renderApiResource($adjustment->lines()->sole(), StockAdjustmentLineResource::class, 'quantity_before,quantity_change,quantity_after,unit_code,cost'))->toMatchArray([
            'quantity_before' => '1.5',
            'quantity_change' => '1',
            'quantity_after'  => '2.5',
            'unit_code'       => $this->kilo->code,
            'cost'            => '2000',
        ]);
});

it('takes back the quantity it showed, even when it does not end in the unit', function (): void {
    $dozen = Unit::factory()->create(['organization_id' => null, 'group_id' => $this->group->id, 'ratio' => 12]);
    app(UnitCache::class)->rewarmUnits();
    ($this->stock)($this->rice, $this->shop, 10, 1000);
    $shown = ($this->refusals)(StockAdjustmentMode::Absolute, [['quantity' => 1, 'expected_quantity' => 1, 'unit_code' => $dozen->code]])[0]['context']['on_hand'];

    ($this->adjust)(StockAdjustmentMode::Absolute, [['quantity' => 1, 'expected_quantity' => $shown, 'unit_code' => $dozen->code]]);

    expect($shown)->toBe('0.8333333333')
        ->and(($this->onHand)($this->rice, $this->shop))->toBe(12);
});

it('names the line whose chosen lots hold too few goods', function (): void {
    $depot = ($this->newLocation)('Depot');
    ($this->stock)($this->rice, $this->shop, 10, 1000);
    ($this->stock)($this->rice, $depot, 5, 500);
    $small = ($this->stock)($this->rice, $depot, 2, 200);

    $errors = ($this->refusals)(StockAdjustmentMode::Absolute, [
        ['quantity' => 10, 'expected_quantity' => 10],
        ['quantity' => 3, 'expected_quantity' => 7, 'stock_location_id' => $depot->id, 'stock_ids' => [$small->id]],
    ]);

    expect($errors)->toBe([[
        'line'    => 1,
        'code'    => 'lots_short',
        'context' => ['stock_location_id' => $depot->id, 'catalog_item_id' => $this->rice->id, 'requested' => '4', 'available' => '2', 'unit_code' => $this->gram->code],
    ]]);
});

it('names together every line whose quantity is refused, and changes nothing', function (): void {
    $depot = ($this->newLocation)('Depot');
    $cellar = ($this->newLocation)('Cellar');
    $beans = ($this->newItem)('BEANS');
    ($this->stock)($this->rice, $this->shop, 9, 900);
    ($this->stock)($this->rice, $depot, 4, 400);

    $errors = ($this->refusals)(StockAdjustmentMode::Absolute, [
        ['quantity' => 12, 'expected_quantity' => 10],
        ['quantity' => 3, 'expected_quantity' => 4, 'stock_location_id' => $depot->id],
        ['quantity' => 2, 'expected_quantity' => 0, 'stock_location_id' => $cellar->id],
        ['quantity' => 0, 'expected_quantity' => 0, 'catalog_item_id' => $beans->id, 'total_cost' => '10'],
    ]);

    expect(array_column($errors, 'code', 'line'))->toBe([0 => 'stock_changed', 2 => 'cost_required', 3 => 'cost_not_needed'])
        ->and($errors[0]['context'])->toBe([
            'stock_location_id' => $this->shop->id, 'catalog_item_id' => $this->rice->id, 'on_hand' => '9', 'unit_code' => $this->gram->code,
        ])
        ->and(($this->onHand)($this->rice, $depot))->toBe(4)
        ->and(StockAdjustment::query()->count())->toBe(0);
});

it('refuses a difference that takes more than there is', function (): void {
    ($this->stock)($this->rice, $this->shop, 4, 400);

    expect(array_column(($this->refusals)(StockAdjustmentMode::Relative, [['quantity' => -5]]), 'code'))->toBe(['quantity_below_zero'])
        ->and(array_column(($this->refusals)(StockAdjustmentMode::Relative, [['quantity' => 2, 'total_cost' => '50']]), 'code'))->toBe(['cost_not_needed']);
});

it('refuses to go below the blocked goods, naming who holds them', function (): void {
    ($this->stock)($this->rice, $this->shop, 10, 1000);
    $sale = Str::uuid7()->toString();
    $this->inventory->recordTransaction([
        'idempotency_key'  => $sale,
        'reference_type'   => 'sale_sale',
        'reference_id'     => $sale,
        'transaction_type' => TransactionType::Block->value,
        'movements'        => [[
            'item_id'     => $this->rice->inventoryItem()->firstOrFail()->id,
            'location_id' => $this->shop->inventoryLocation()->firstOrFail()->id,
            'quantity'    => 6,
            'unit_code'   => $this->gram->code,
        ]],
    ]);

    try {
        ($this->adjust)(StockAdjustmentMode::Absolute, [['quantity' => 5, 'expected_quantity' => 10]]);
        $this->fail('The adjustment should have been refused.');
    } catch (AdjustmentBelowBlockedException $exception) {
        expect($exception->context()['blocks'])->toBe([['reference_type' => 'sale_sale', 'reference_id' => $sale, 'quantity' => '6']]);
    }

    expect(StockAdjustment::query()->count())->toBe(0);

    ($this->adjust)(StockAdjustmentMode::Absolute, [['quantity' => 6, 'expected_quantity' => 10]]);
    expect(($this->onHand)($this->rice, $this->shop))->toBe(6);
});

it('reports what the inventory refuses on the line the user sent', function (): void {
    $milk = ($this->newItem)('MILK', ['is_expirable' => true]);
    ($this->stock)($this->rice, $this->shop, 10, 1000);

    $lines = fn (array $milkLine): array => [
        ['quantity' => 10, 'expected_quantity' => 10],
        ['quantity' => 3, 'expected_quantity' => 0, 'total_cost' => '30', 'catalog_item_id' => $milk->id, ...$milkLine],
    ];

    try {
        ($this->adjust)(StockAdjustmentMode::Absolute, $lines([]));
        $this->fail('The adjustment should have been refused.');
    } catch (ValidationException $exception) {
        expect(array_keys($exception->errors()))->toBe(['lines.1.expiration_date']);
    }

    ($this->adjust)(StockAdjustmentMode::Absolute, $lines(['expiration_date' => '2030-01-01']));
    expect(InventoryStock::query()->where('item_id', $milk->inventoryItem()->firstOrFail()->id)->sole()->expiration_date->toDateString())->toBe('2030-01-01');
});

it('names together every line about a stock that cannot be adjusted', function (): void {
    ($this->stock)($this->rice, $this->shop, 10, 1000);
    $foreignLocation = StockLocation::factory()->create(['organization_id' => $this->otherOrganizationId]);
    $closed = ($this->newLocation)('Closed');
    $closed->inventoryLocation()->firstOrFail()->update(['is_active' => false]);
    $retired = ($this->newItem)('RETIRED');
    $retired->update(['is_active' => false]);
    $untracked = ($this->newItem)('UNTRACKED', ['stock_tracking_enabled' => false]);
    $otherUnit = Unit::factory()->create(['organization_id' => null, 'group_id' => UnitGroup::factory()->create(['organization_id' => null])->id, 'ratio' => 1]);
    app(UnitCache::class)->rewarmUnits();

    $errors = ($this->refusals)(StockAdjustmentMode::Relative, [
        ['quantity' => 1],
        ['quantity' => 1],
        ['quantity' => 1, 'stock_location_id' => $foreignLocation->id],
        ['quantity' => 1, 'stock_location_id' => $closed->id],
        ['quantity' => 1, 'catalog_item_id' => Str::uuid7()->toString()],
        ['quantity' => 1, 'catalog_item_id' => $retired->id],
        ['quantity' => 1, 'catalog_item_id' => $untracked->id],
        ['quantity' => 1, 'catalog_item_id' => ($this->newItem)('BEANS')->id, 'unit_code' => $otherUnit->code],
    ]);

    expect(array_column($errors, 'code', 'line'))->toBe([
        1 => 'duplicate_line',
        2 => 'location_invalid',
        3 => 'location_inactive',
        4 => 'catalog_item_invalid',
        5 => 'catalog_item_invalid',
        6 => 'catalog_item_tracking_disabled',
        7 => 'unit_invalid',
    ])->and(($this->onHand)($this->rice, $this->shop))->toBe(10);
});

it('needs the bundle feature to adjust bundles', function (): void {
    $catalogItem = CatalogItem::factory()->bundle()->create(['organization_id' => $this->organizationId, 'unit_group_id' => $this->group->id]);
    Bundle::factory()->forCatalogItem($catalogItem)->create();
    $this->inventory->createItem($catalogItem);
    $line = ['quantity' => 2, 'total_cost' => '500', 'catalog_item_id' => $catalogItem->id];

    $version = subscribeOrganizationTo($this->organizationId, []);
    expect(fn () => ($this->adjust)(StockAdjustmentMode::Relative, [$line]))->toThrow(FeatureUnavailableException::class);

    PlanVersionFeature::factory()->create(['plan_version_id' => $version->id, 'feature_key' => 'catalog.bundle_assembly']);
    ($this->adjust)(StockAdjustmentMode::Relative, [$line]);

    expect(StockAdjustmentLine::query()->sole()->cost)->toBe(500);
});
