<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Lahatre\Catalog\Models\CatalogItem;
use Lahatre\Catalog\Models\Category;
use Lahatre\Catalog\Models\Option;
use Lahatre\Catalog\Models\OptionValue;
use Lahatre\Catalog\Models\Product;
use Lahatre\Catalog\Models\ProductVariant;
use Lahatre\Catalog\Models\StockAdjustment;
use Lahatre\Catalog\Models\StockLocation;
use Lahatre\Iam\Models\MemberRole;
use Lahatre\Iam\Models\OrganizationMember;
use Lahatre\Iam\Models\Permission;
use Lahatre\Iam\Models\Role;
use Lahatre\Iam\Models\User;
use Lahatre\Inventory\Contracts\InventoryInterface;
use Lahatre\Inventory\Models\InventoryStock;
use Lahatre\Master\Models\Unit;
use Lahatre\Master\Models\UnitGroup;
use Lahatre\Master\Support\UnitCache;
use Lahatre\Organization\Models\Organization;
use Lahatre\Sentinel\Facades\Sentinel;

uses(DatabaseTransactions::class);

beforeEach(function (): void {
    $this->withoutMiddleware(ThrottleRequests::class);

    Sentinel::flush();

    $this->organization = Organization::factory()->create([
        'name' => 'Catalog Tenant A',
    ]);
    $this->otherOrganization = Organization::factory()->create([
        'name' => 'Catalog Tenant B',
    ]);

    Sentinel::setTeam($this->organization->id);

    $this->user = User::factory()->create();
    $this->member = OrganizationMember::create([
        'user_id'         => $this->user->id,
        'organization_id' => $this->organization->id,
    ]);

    $this->role = Role::query()->firstOrCreate([
        'name'    => 'catalog-tenant-admin',
        'team_id' => $this->organization->id,
    ]);
    $this->memberRole = MemberRole::create([
        'organization_id' => $this->organization->id,
        'member_id'       => $this->member->id,
        'role_id'         => $this->role->id,
    ]);

    $permissions = [
        'catalog_category.view', 'catalog_category.create', 'catalog_category.update', 'catalog_category.delete',
        'catalog_option.view', 'catalog_option.create', 'catalog_option.update', 'catalog_option.delete',
        'catalog_product.view', 'catalog_product.create', 'catalog_product.update', 'catalog_product.delete',
        'catalog_product.create_variant', 'catalog_product.update_variant', 'catalog_product.delete_variant',
        'catalog_bundle.assemble',
        'catalog_bundle.manage_composition',
        'catalog_stock_location.view', 'catalog_stock_location.create', 'catalog_stock_location.update', 'catalog_stock_location.delete',
        'catalog_stock_adjustment.view', 'catalog_stock_adjustment.create',
        'catalog_stock_transfer.view', 'catalog_stock_transfer.create', 'catalog_stock_transfer.update', 'catalog_stock_transfer.delete', 'catalog_stock_transfer.complete', 'catalog_stock_transfer.cancel',
    ];

    collect($permissions)->each(function (string $permissionName): void {
        Permission::query()->firstOrCreate([
            'name' => $permissionName,
        ]);
    });
    $this->memberRole->role->givePermission($permissions);

    $token = $this->user->createToken('tenant-token');
    $token->accessToken->update([
        'metadata' => [
            'organization_id' => $this->organization->id,
            'member_id'       => $this->member->id,
            'member_role_id'  => $this->memberRole->id,
            'role_id'         => $this->role->id,
        ],
    ]);
    $this->withToken($token->plainTextToken);
});

it('scopes tenant-owned catalog relations across lazy eager aggregate and pivot queries', function (): void {
    $product = Product::factory()->create([
        'organization_id' => $this->organization->id,
    ]);
    $otherProduct = Product::factory()->create([
        'organization_id' => $this->otherOrganization->id,
    ]);
    $category = Category::factory()->create([
        'organization_id' => $this->organization->id,
    ]);
    $otherCategory = Category::factory()->create([
        'organization_id' => $this->otherOrganization->id,
    ]);

    $product->categories()->attach($category, [
        'organization_id' => $this->organization->id,
    ]);
    $otherProduct->categories()->attach($otherCategory, [
        'organization_id' => $this->otherOrganization->id,
    ]);

    expect($product->categories)->toHaveCount(1)
        ->and($product->categories->first()->is($category))->toBeTrue();

    $product->load('categories');
    expect($product->categories)->toHaveCount(1)
        ->and($product->categories->first()->is($category))->toBeTrue();

    $queriedProduct = Product::query()
        ->whereHas('categories', fn ($query) => $query->whereKey($category->id))
        ->withCount('categories')
        ->with('categories')
        ->findOrFail($product->id);

    expect($queriedProduct->categories_count)->toBe(1)
        ->and($queriedProduct->categories->first()->is($category))->toBeTrue();

    expect(Product::query()
        ->whereHas('categories', fn ($query) => $query->whereKey($otherCategory->id))
        ->whereKey($product->id)
        ->exists())->toBeFalse();

    expect(fn (): bool => DB::table('catalog_product_categories')->insert([
        'id'              => (string) str()->uuid(),
        'organization_id' => $this->organization->id,
        'product_id'      => $product->id,
        'category_id'     => $otherCategory->id,
    ]))->toThrow(QueryException::class);
});

it('enforces tenancy matrix for categories', function (): void {
    $category = Category::factory()->create([
        'organization_id' => $this->organization->id,
        'name'            => 'Electronics',
    ]);
    $otherCategory = Category::factory()->create([
        'organization_id' => $this->otherOrganization->id,
        'name'            => 'Other Org Category',
    ]);

    $this->getJson('/v1/catalog/categories')
        ->assertOk()
        ->assertJsonFragment(['id' => $category->id])
        ->assertJsonMissing(['id' => $otherCategory->id]);

    $this->getJson("/v1/catalog/categories/{$category->id}")->assertOk();
    $this->getJson("/v1/catalog/categories/{$otherCategory->id}")->assertForbidden();

    $created = $this->postJson('/v1/catalog/categories?response=resource', [
        'name'      => 'Smartphones',
        'is_active' => true,
    ])->assertCreated();

    $createdId = (string) $created->json('data.id');
    expect(Category::query()->findOrFail($createdId)->organization_id)->toBe($this->organization->id);

    $this->putJson("/v1/catalog/categories/{$category->id}?response=resource", [
        'name'      => 'Gadgets',
        'is_active' => true,
    ])->assertOk();
    $this->putJson("/v1/catalog/categories/{$otherCategory->id}", [
        'name'      => 'Hacked',
        'is_active' => true,
    ])->assertForbidden();

    $this->deleteJson("/v1/catalog/categories/{$createdId}")->assertNoContent();
    $this->getJson("/v1/catalog/categories/{$createdId}")->assertNotFound();
    expect(Category::withTrashed()->whereKey($createdId)->exists())->toBeTrue();
    $this->deleteJson("/v1/catalog/categories/{$otherCategory->id}")->assertForbidden();
});

it('renders stock locations and their optional address through the catalog api', function (): void {
    $created = $this->postJson('/v1/catalog/stock-locations?response=resource&include=address', [
        'name'      => 'Main Warehouse',
        'is_active' => true,
        'address'   => [
            'line'    => '1 Main Street',
            'city'    => 'Cotonou',
            'country' => 'Benin',
        ],
    ])->assertCreated()
        ->assertJsonPath('data.handle', 'main-warehouse')
        ->assertJsonPath('data.address.line', '1 Main Street')
        ->assertJsonPath('data.address.city', 'Cotonou');

    $locationId = (string) $created->json('data.id');

    $this->getJson('/v1/catalog/stock-locations?include=address')
        ->assertOk()
        ->assertJsonPath('data.0.id', $locationId)
        ->assertJsonPath('data.0.address.country', 'Benin');

    $this->patchJson("/v1/catalog/stock-locations/{$locationId}?response=resource&include=address", [
        'is_active' => false,
        'address'   => [
            'line'    => '2 Reserve Street',
            'city'    => 'Porto-Novo',
            'country' => 'Benin',
        ],
    ])->assertOk()
        ->assertJsonPath('data.is_active', false)
        ->assertJsonPath('data.address.line', '2 Reserve Street');

    $this->deleteJson("/v1/catalog/stock-locations/{$locationId}")
        ->assertNoContent();
});

it('transfers tracked catalog stock through the catalog api', function (): void {
    $unitGroup = UnitGroup::factory()->create(['organization_id' => null]);
    $unit = Unit::factory()->create([
        'organization_id' => null,
        'group_id'        => $unitGroup->id,
        'ratio'           => 1,
    ]);
    app(UnitCache::class)->rewarmUnits();

    $sourceResponse = $this->postJson('/v1/catalog/stock-locations?response=resource', [
        'name'      => 'Transfer Source',
        'is_active' => true,
    ])->assertCreated();
    $destinationResponse = $this->postJson('/v1/catalog/stock-locations?response=resource', [
        'name'      => 'Transfer Destination',
        'is_active' => true,
    ])->assertCreated();

    $source = StockLocation::query()->findOrFail($sourceResponse->json('data.id'));
    $destination = StockLocation::query()->findOrFail($destinationResponse->json('data.id'));
    $inventory = app(InventoryInterface::class);
    $inventory->createLocation($source);
    $inventory->createLocation($destination);

    $variant = createCatalogProductVariant([], [
        'organization_id' => $this->organization->id,
        'unit_group_id'   => $unitGroup->id,
        'sku'             => 'HTTP-TRANSFER-ITEM',
    ]);
    $catalogItem = CatalogItem::query()->findOrFail($variant->id);
    $inventoryItem = $inventory->createItem($catalogItem);
    $sourceInventoryLocation = $source->inventoryLocation()->firstOrFail();
    InventoryStock::factory()->create([
        'organization_id' => $this->organization->id,
        'item_id'         => $inventoryItem->id,
        'location_id'     => $sourceInventoryLocation->id,
        'quantity'        => 3,
        'remaining'       => 3,
        'unit_cost'       => 1_500,
        'currency_code'   => 'XOF',
        'base_unit_code'  => $unit->code,
    ]);

    $draft = $this->postJson('/v1/catalog/stock-transfers?response=resource&include=lines.item', [
        'source_location_id'      => $source->id,
        'destination_location_id' => $destination->id,
        'lines'                   => [[
            'catalog_item_id' => $variant->id,
            'quantity'        => 2,
            'unit_code'       => $unit->code,
        ]],
    ])->assertCreated()
        ->assertJsonPath('data.status', 'draft')
        ->assertJsonCount(1, 'data.lines')
        ->assertJsonPath('data.lines.0.item.id', $variant->id);

    $this->postJson('/v1/catalog/stock-transfers/'.$draft->json('data.id').'/complete?response=resource')
        ->assertOk()
        ->assertJsonPath('data.status', 'completed')
        ->assertJsonPath('data.inventory_transaction_id', fn (mixed $value): bool => is_string($value))
        ->assertJsonMissingPath('data.lines');

    $this->postJson('/v1/catalog/stock-transfers/'.$draft->json('data.id').'/complete?response=resource&include=lines.item')
        ->assertOk()
        ->assertJsonPath('data.lines.0.item.id', $variant->id);

    $this->postJson('/v1/catalog/stock-transfers/'.$draft->json('data.id').'/cancel?response=resource')
        ->assertOk()
        ->assertJsonPath('data.status', 'cancelled')
        ->assertJsonMissingPath('data.lines');

    $this->postJson('/v1/catalog/stock-transfers/'.$draft->json('data.id').'/cancel?response=resource&include=lines.item')
        ->assertOk()
        ->assertJsonPath('data.lines.0.item.id', $variant->id);
});

it('adjusts tracked catalog stock through the catalog api', function (): void {
    $unitGroup = UnitGroup::factory()->create(['organization_id' => null]);
    $unit = Unit::factory()->create(['organization_id' => null, 'group_id' => $unitGroup->id, 'ratio' => 1]);
    app(UnitCache::class)->rewarmUnits();
    $location = StockLocation::factory()->create(['organization_id' => $this->organization->id]);
    $variant = createCatalogProductVariant([], [
        'organization_id' => $this->organization->id,
        'unit_group_id'   => $unitGroup->id,
        'sku'             => 'HTTP-ADJUSTMENT-ITEM',
    ]);
    $inventory = app(InventoryInterface::class);
    $inventory->createLocation($location);
    $inventory->createItem(CatalogItem::query()->findOrFail($variant->id));
    $line = fn (array $line): array => $line + ['stock_location_id' => $location->id, 'catalog_item_id' => $variant->id, 'unit_code' => $unit->code];

    $created = $this->postJson('/v1/catalog/stock-adjustments?response=resource&include=lines.item,lines.stock_location', [
        'mode'   => 'absolute',
        'reason' => 'First count',
        'lines'  => [$line(['quantity' => 12, 'expected_quantity' => 0, 'total_cost' => 6000])],
    ])->assertCreated()
        ->assertJsonPath('data.mode', 'absolute')
        ->assertJsonPath('data.reason', 'First count')
        ->assertJsonPath('data.created_by', $this->memberRole->id)
        ->assertJsonPath('data.lines.0.quantity_before', '0')
        ->assertJsonPath('data.lines.0.quantity_change', '12')
        ->assertJsonPath('data.lines.0.quantity_after', '12')
        ->assertJsonPath('data.lines.0.cost', '6000')
        ->assertJsonPath('data.lines.0.item.id', $variant->id)
        ->assertJsonPath('data.lines.0.stock_location.id', $location->id);

    $this->postJson('/v1/catalog/stock-adjustments', [
        'mode'   => 'relative',
        'reason' => 'Jean took 4 for personal use',
        'lines'  => [$line(['quantity' => -4])],
    ])->assertNoContent();

    $this->getJson('/v1/catalog/stock-adjustments?include=lines')
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.lines.0.quantity_change', '-4')
        ->assertJsonPath('data.0.lines.0.cost', '-2000');

    $this->postJson('/v1/catalog/stock-adjustments', [
        'mode'   => 'absolute',
        'reason' => 'Late count',
        'lines'  => [$line(['quantity' => 11, 'expected_quantity' => 12])],
    ])->assertUnprocessable()
        ->assertJsonPath('code', 'stock_adjustment.lines_refused')
        ->assertJsonPath('context.errors.0.code', 'stock_changed')
        ->assertJsonPath('context.errors.0.context.on_hand', '8');

    $adjustmentUri = '/v1/catalog/stock-adjustments/'.$created->json('data.id');
    $this->getJson($adjustmentUri)->assertOk();
    $this->patchJson($adjustmentUri, [])->assertMethodNotAllowed();
    $this->deleteJson($adjustmentUri)->assertMethodNotAllowed();

    $foreign = StockAdjustment::factory()->create(['organization_id' => $this->otherOrganization->id]);
    $this->getJson("/v1/catalog/stock-adjustments/{$foreign->id}")->assertForbidden();

    $this->memberRole->role->revokePermission(['catalog_stock_adjustment.create']);
    $this->postJson('/v1/catalog/stock-adjustments', [
        'mode'   => 'relative',
        'reason' => 'Not allowed',
        'lines'  => [$line(['quantity' => 1])],
    ])->assertForbidden();
});

it('refuses a stock adjustment whose quantities do not follow its mode', function (string $mode, array $line, string $field): void {
    $this->postJson('/v1/catalog/stock-adjustments', [
        'mode'   => $mode,
        'reason' => 'Count',
        'lines'  => [$line + ['stock_location_id' => fake()->uuid(), 'catalog_item_id' => fake()->uuid(), 'unit_code' => 'piece']],
    ])->assertUnprocessable()
        ->assertOnlyJsonValidationErrors("lines.0.{$field}");
})->with([
    'a count without the quantity shown'  => ['absolute', ['quantity' => 5], 'expected_quantity'],
    'a negative count'                    => ['absolute', ['quantity' => -1, 'expected_quantity' => 5], 'quantity'],
    'a difference of nothing'             => ['relative', ['quantity' => 0], 'quantity'],
    'a difference with an expected stock' => ['relative', ['quantity' => 5, 'expected_quantity' => 5], 'expected_quantity'],
]);

it('requires the reason of a stock adjustment', function (): void {
    $this->postJson('/v1/catalog/stock-adjustments', [
        'mode'   => 'relative',
        'reason' => ' ',
        'lines'  => [['quantity' => 1, 'stock_location_id' => fake()->uuid(), 'catalog_item_id' => fake()->uuid(), 'unit_code' => 'piece']],
    ])->assertUnprocessable()->assertOnlyJsonValidationErrors('reason');
});

it('enforces tenancy matrix for products and variants', function (): void {
    $unitGroup = UnitGroup::factory()->create(['organization_id' => null]);
    Unit::factory()->create([
        'group_id'        => $unitGroup->id,
        'ratio'           => 1,
        'organization_id' => null,
    ]);
    app(UnitCache::class)->rewarmUnits();

    $product = Product::factory()->create([
        'organization_id' => $this->organization->id,
        'name'            => 'My Product',
    ]);
    $otherProduct = Product::factory()->create([
        'organization_id' => $this->otherOrganization->id,
        'name'            => 'Other Product',
    ]);

    $catalogItem = CatalogItem::factory()->create([
        'organization_id' => $this->organization->id,
        'unit_group_id'   => $unitGroup->id,
    ]);
    $variant = ProductVariant::factory()->forCatalogItem($catalogItem)->create([
        'product_id' => $product->id,
    ]);
    /** @var CatalogItem $catalogItem */
    $catalogItem = $variant->catalogItem()->firstOrFail();
    app(InventoryInterface::class)->createItem($catalogItem);
    $productCategory = Category::factory()->create([
        'organization_id' => $this->organization->id,
    ]);
    $product->categories()->attach($productCategory, [
        'organization_id' => $this->organization->id,
    ]);
    $otherCatalogItem = CatalogItem::factory()->create([
        'organization_id' => $this->organization->id,
        'unit_group_id'   => $unitGroup->id,
    ]);
    ProductVariant::factory()->forCatalogItem($otherCatalogItem)->create([
        'product_id' => $product->id,
    ]);
    $otherCatalogItem = CatalogItem::factory()->create([
        'organization_id' => $this->otherOrganization->id,
        'unit_group_id'   => $unitGroup->id,
    ]);
    $otherVariant = ProductVariant::factory()->forCatalogItem($otherCatalogItem)->create([
        'product_id' => $otherProduct->id,
    ]);
    $inactiveProduct = Product::factory()->create([
        'organization_id' => $this->organization->id,
        'name'            => 'Inactive Product',
    ]);
    $inactiveCatalogItem = CatalogItem::factory()->create([
        'organization_id' => $this->organization->id,
        'unit_group_id'   => $unitGroup->id,
        'is_active'       => false,
    ]);
    ProductVariant::factory()->forCatalogItem($inactiveCatalogItem)->create([
        'product_id' => $inactiveProduct->id,
    ]);

    $this->getJson('/v1/catalog/products')
        ->assertOk()
        ->assertJsonFragment(['id' => $product->id])
        ->assertJsonMissing(['id' => $otherProduct->id]);
    $this->getJson('/v1/catalog/products?has_active_variant=1')
        ->assertOk()
        ->assertJsonFragment(['id' => $product->id])
        ->assertJsonMissing(['id' => $inactiveProduct->id]);
    $this->getJson('/v1/catalog/products?has_active_variant=0')
        ->assertOk()
        ->assertJsonFragment(['id' => $inactiveProduct->id])
        ->assertJsonMissing(['id' => $product->id]);

    $this->getJson("/v1/catalog/products/{$product->id}")
        ->assertOk()
        ->assertJsonMissingPath('data.is_active')
        ->assertJsonMissingPath('data.categories')
        ->assertJsonMissingPath('data.options')
        ->assertJsonMissingPath('data.variants');
    $this->getJson("/v1/catalog/products/{$product->id}?include=categories")
        ->assertOk()
        ->assertJsonPath('data.categories.0.id', $productCategory->id)
        ->assertJsonMissingPath('data.options')
        ->assertJsonMissingPath('data.variants');
    $this->getJson("/v1/catalog/products/{$product->id}?include=variants")
        ->assertOk()
        ->assertJsonPath('data.variants.0.id', $variant->id)
        ->assertJsonMissingPath('data.categories')
        ->assertJsonMissingPath('data.options');
    $this->getJson("/v1/catalog/products/{$otherProduct->id}")->assertForbidden();

    $createdProduct = $this->postJson('/v1/catalog/products?response=resource', [
        'name'     => 'Created Product',
        'variants' => [[
            'sku'            => 'CREATED-001',
            'unit_group_id'  => $unitGroup->id,
            'tax_profile_id' => null,
            'is_active'      => true,
            'options'        => [['name' => 'color', 'value' => 'white']],
        ]],
    ])->assertCreated();

    $createdProductId = (string) $createdProduct->json('data.id');
    expect(Product::query()->findOrFail($createdProductId)->organization_id)->toBe($this->organization->id);
    $this->getJson("/v1/catalog/products/{$createdProductId}?fields=options")
        ->assertOk()
        ->assertJsonPath('data.options.0.name', 'color')
        ->assertJsonMissingPath('data.categories')
        ->assertJsonMissingPath('data.variants');

    $this->putJson("/v1/catalog/products/{$product->id}?response=resource", [
        'name' => 'Updated Product',
    ])->assertOk();
    $this->putJson("/v1/catalog/products/{$otherProduct->id}", [
        'name' => 'Hacked',
    ])->assertForbidden();

    $this->getJson("/v1/catalog/products/{$product->id}/variants")->assertOk();
    $this->getJson("/v1/catalog/products/{$otherProduct->id}/variants")->assertForbidden();
    $variant->attachLabels(['status' => ['active']]);

    $variantResponse = $this->getJson("/v1/catalog/products/{$product->id}/variants/{$variant->id}")
        ->assertOk();
    expect($variantResponse->json('data.labels'))->toBeNull();

    $this->getJson("/v1/catalog/products/{$product->id}/variants/{$variant->id}?include=labels")
        ->assertOk()
        ->assertJsonPath('data.labels.0.value', 'active');
    $this->getJson("/v1/catalog/products/{$otherProduct->id}/variants/{$otherVariant->id}")->assertNotFound();

    $createdVariant = $this->postJson("/v1/catalog/products/{$product->id}/variants?response=resource", [
        'variants' => [[
            'sku'            => 'CREATED-VAR-001',
            'unit_group_id'  => $unitGroup->id,
            'tax_profile_id' => null,
            'is_active'      => true,
            'options'        => [['name' => 'size', 'value' => 'm']],
        ]],
    ])->assertCreated();

    $createdVariantId = (string) $createdVariant->json('data.0.id');
    expect(ProductVariant::query()->findOrFail($createdVariantId)->organization_id)->toBe($this->organization->id);

    $this->patchJson("/v1/catalog/products/{$product->id}/variants/activation", [
        'is_active' => false,
    ])->assertNoContent();

    expect(CatalogItem::query()->whereKey($variant->id)->value('is_active'))->toBeFalse()
        ->and(CatalogItem::query()->whereKey($createdVariantId)->value('is_active'))->toBeFalse()
        ->and(CatalogItem::query()->whereKey($otherVariant->id)->value('is_active'))->toBeTrue();

    $this->patchJson("/v1/catalog/products/{$product->id}/variants/{$variant->id}?response=resource", [
        'sku' => 'UPDATED-VAR-SKU',
    ])->assertOk();
    $this->patchJson("/v1/catalog/products/{$otherProduct->id}/variants/{$otherVariant->id}", [
        'sku' => 'HACKED',
    ])->assertNotFound();

    $this->deleteJson("/v1/catalog/products/{$product->id}/variants/{$createdVariantId}")->assertNoContent();
    $this->getJson("/v1/catalog/products/{$product->id}/variants/{$createdVariantId}")->assertNotFound();
    expect(ProductVariant::withTrashed()->whereKey($createdVariantId)->exists())->toBeTrue();
    $this->deleteJson("/v1/catalog/products/{$otherProduct->id}/variants/{$otherVariant->id}")->assertNotFound();
    $this->deleteJson("/v1/catalog/products/{$createdProductId}")->assertNoContent();
    $this->getJson("/v1/catalog/products/{$createdProductId}")->assertNotFound();
    expect(Product::withTrashed()->whereKey($createdProductId)->exists())->toBeTrue();
    $this->deleteJson("/v1/catalog/products/{$otherProduct->id}")->assertForbidden();
});

it('enforces tenancy matrix for options and option values', function (): void {
    $option = Option::factory()->create([
        'organization_id' => $this->organization->id,
        'name'            => 'Color',
    ]);
    $otherOption = Option::factory()->create([
        'organization_id' => $this->otherOrganization->id,
        'name'            => 'Other Color',
    ]);
    $value = OptionValue::factory()->create([
        'organization_id' => $this->organization->id,
        'option_id'       => $option->id,
        'value'           => 'Blue',
    ]);
    $otherValue = OptionValue::factory()->create([
        'organization_id' => $this->otherOrganization->id,
        'option_id'       => $otherOption->id,
        'value'           => 'Red',
    ]);

    $this->getJson('/v1/catalog/options')
        ->assertOk()
        ->assertJsonFragment(['id' => $option->id])
        ->assertJsonMissing(['id' => $otherOption->id]);

    $this->getJson("/v1/catalog/options/{$option->id}")->assertOk();

    $createdOption = $this->postJson('/v1/catalog/options?response=resource', [
        'name'   => 'Size',
        'values' => ['Large'],
    ])->assertCreated();
    $createdOptionId = (string) $createdOption->json('data.id');
    expect(Option::query()->findOrFail($createdOptionId)->organization_id)->toBe($this->organization->id);

    $this->putJson("/v1/catalog/options/{$createdOptionId}?response=resource", [
        'name'   => 'Material',
        'values' => ['Cotton'],
    ])->assertOk();
    $this->deleteJson("/v1/catalog/options/{$createdOptionId}")->assertNoContent();
    $this->getJson("/v1/catalog/options/{$createdOptionId}")->assertNotFound();
    expect(Option::withTrashed()->whereKey($createdOptionId)->exists())->toBeTrue();

    $this->getJson("/v1/catalog/options/{$option->id}/values")->assertOk();
    $this->getJson("/v1/catalog/options/{$otherOption->id}/values")->assertForbidden();
    $this->getJson("/v1/catalog/options/{$option->id}/values/{$value->id}")->assertOk();
    $this->getJson("/v1/catalog/options/{$otherOption->id}/values/{$otherValue->id}")->assertNotFound();

    $createdValue = $this->postJson("/v1/catalog/options/{$option->id}/values?response=resource", [
        'values' => ['Yellow'],
    ])->assertCreated();
    $createdValueId = (string) $createdValue->json('data.0.id');
    expect(OptionValue::query()->findOrFail($createdValueId)->organization_id)->toBe($this->organization->id);

    $this->putJson("/v1/catalog/options/{$option->id}/values/{$value->id}?response=resource", [
        'value' => 'Cyan',
    ])->assertOk();
    $this->putJson("/v1/catalog/options/{$otherOption->id}/values/{$otherValue->id}", [
        'value' => 'Hacked',
    ])->assertNotFound();

    $this->deleteJson("/v1/catalog/options/{$option->id}/values/{$createdValueId}")->assertNoContent();
    $this->getJson("/v1/catalog/options/{$option->id}/values/{$createdValueId}")->assertNotFound();
    expect(OptionValue::withTrashed()->whereKey($createdValueId)->exists())->toBeTrue();
    $this->deleteJson("/v1/catalog/options/{$otherOption->id}/values/{$otherValue->id}")->assertNotFound();
});

it('rejects nested catalog bindings when child does not belong to parent', function (): void {
    $unitGroup = UnitGroup::factory()->create(['organization_id' => null]);
    Unit::factory()->create([
        'group_id'        => $unitGroup->id,
        'ratio'           => 1,
        'organization_id' => null,
    ]);
    app(UnitCache::class)->rewarmUnits();

    $productA = Product::factory()->create([
        'organization_id' => $this->organization->id,
        'name'            => 'Product A',
    ]);
    $productB = Product::factory()->create([
        'organization_id' => $this->organization->id,
        'name'            => 'Product B',
    ]);

    $catalogItemOfB = CatalogItem::factory()->create([
        'organization_id' => $this->organization->id,
        'unit_group_id'   => $unitGroup->id,
    ]);
    $variantOfB = ProductVariant::factory()->forCatalogItem($catalogItemOfB)->create([
        'product_id' => $productB->id,
    ]);

    $optionA = Option::factory()->create([
        'organization_id' => $this->organization->id,
        'name'            => 'Color',
    ]);
    $optionB = Option::factory()->create([
        'organization_id' => $this->organization->id,
        'name'            => 'Size',
    ]);

    $valueOfB = OptionValue::factory()->create([
        'organization_id' => $this->organization->id,
        'option_id'       => $optionB->id,
        'value'           => 'XL',
    ]);

    $this->getJson("/v1/catalog/products/{$productA->id}/variants/{$variantOfB->id}")
        ->assertNotFound();
    $this->patchJson("/v1/catalog/products/{$productA->id}/variants/{$variantOfB->id}", [
        'sku' => 'SHOULD-NOT-PASS',
    ])->assertNotFound();
    $this->deleteJson("/v1/catalog/products/{$productA->id}/variants/{$variantOfB->id}")
        ->assertNotFound();

    $this->getJson("/v1/catalog/options/{$optionA->id}/values/{$valueOfB->id}")
        ->assertNotFound();
    $this->putJson("/v1/catalog/options/{$optionA->id}/values/{$valueOfB->id}", [
        'value' => 'SHOULD-NOT-PASS',
    ])->assertNotFound();
    $this->deleteJson("/v1/catalog/options/{$optionA->id}/values/{$valueOfB->id}")
        ->assertNotFound();
});
