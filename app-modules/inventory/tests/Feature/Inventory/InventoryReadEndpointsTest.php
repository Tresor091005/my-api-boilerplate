<?php

declare(strict_types=1);

use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Str;
use Lahatre\Iam\Http\Middleware\ResolveAuthContext;
use Lahatre\Iam\Http\Middleware\SetTeamPermissionsId;
use Lahatre\Iam\Models\MemberRole;
use Lahatre\Iam\Models\OrganizationMember;
use Lahatre\Iam\Models\Permission;
use Lahatre\Iam\Models\Role;
use Lahatre\Iam\Models\User;
use Lahatre\Inventory\Enums\DeductionStrategy;
use Lahatre\Inventory\Enums\MovementType;
use Lahatre\Inventory\Enums\TransactionType;
use Lahatre\Inventory\Models\InventoryItem;
use Lahatre\Inventory\Models\InventoryLocation;
use Lahatre\Inventory\Models\InventoryMovement;
use Lahatre\Inventory\Models\InventoryStock;
use Lahatre\Inventory\Models\InventoryTransaction;
use Lahatre\Inventory\Services\InventoryService;
use Lahatre\Inventory\Tests\Concerns\InteractsWithInventoryTestFixtures;
use Lahatre\Master\Contracts\MasterInterface;
use Lahatre\Master\Models\Currency;
use Lahatre\Master\Models\Unit;
use Lahatre\Master\Models\UnitGroup;
use Lahatre\Master\Support\UnitCache;
use Lahatre\Sentinel\Facades\Sentinel;

uses(RefreshDatabase::class, InteractsWithInventoryTestFixtures::class);

beforeEach(function (): void {
    $this->withoutMiddleware([
        Authenticate::class,
        ThrottleRequests::class,
        ResolveAuthContext::class,
        SetTeamPermissionsId::class,
    ]);
    $this->ensureInventoryTestTables();
    Sentinel::flush();

    $user = User::factory()->create();
    $member = OrganizationMember::create([
        'user_id'         => $user->id,
        'organization_id' => $this->organizationId,
    ]);
    $role = Role::query()->create([
        'name'    => 'inventory-read-test-role',
        'team_id' => $this->organizationId,
    ]);
    $memberRole = MemberRole::create([
        'organization_id' => $this->organizationId,
        'member_id'       => $member->id,
        'role_id'         => $role->id,
    ]);
    $permissions = [
        'inventory_stock.view',
        'inventory_stock.update',
        'inventory_movement.view',
        'inventory_transaction.view',
    ];
    foreach ($permissions as $permission) {
        Permission::query()->create([
            'name' => $permission,
        ]);
    }
    $memberRole->role->givePermission($permissions);
    authContext()->setContext($user, [
        'organization_id' => $this->organizationId,
        'member_id'       => $member->id,
        'member_role_id'  => $memberRole->id,
        'role_id'         => $role->id,
    ]);
    auth('sanctum')->setUser($user);

    $this->inventoryService = app(InventoryService::class);
    $this->currency = Currency::factory()->create();
    currentTestCase()->configureInventoryCurrency($this->currency->code);
    $this->group = UnitGroup::factory()->create();
    $this->unit = Unit::factory()->create([
        'ratio'    => 1,
        'group_id' => $this->group->id,
    ]);
});

it('groups open lots by item and location, each in the order they are deducted, across cursor pages', function (): void {
    $expirable = InventoryItem::factory()->create(['base_unit_code' => $this->unit->code, 'deduction_strategy' => DeductionStrategy::Fefo, 'is_expirable' => true]);
    $plain = InventoryItem::factory()->create(['base_unit_code' => $this->unit->code, 'deduction_strategy' => null, 'is_expirable' => false]);
    $locationA = InventoryLocation::factory()->create();
    $locationB = InventoryLocation::factory()->create();
    $lot = fn (InventoryItem $item, InventoryLocation $location, int $daysAgo, ?int $expiresIn, int $remaining = 10): InventoryStock => InventoryStock::factory()->for($item, 'item')->for($location, 'location')->create([
        'base_unit_code'  => $this->unit->code,
        'currency_code'   => $this->currency->code,
        'quantity'        => 10,
        'remaining'       => $remaining,
        'expiration_date' => $expiresIn === null ? null : today()->addDays($expiresIn),
        'created_at'      => now()->subDays($daysAgo),
    ]);

    $groups = [
        $expirable->id.$locationA->id => [$lot($expirable, $locationA, 1, 5)->id, $lot($expirable, $locationA, 3, 10)->id, $lot($expirable, $locationA, 9, null)->id],
        $expirable->id.$locationB->id => [$lot($expirable, $locationB, 2, 7)->id],
        $plain->id.$locationA->id     => [$lot($plain, $locationA, 4, null)->id, $lot($plain, $locationA, 2, 3)->id, $lot($plain, $locationA, 1, null)->id],
        $plain->id.$locationB->id     => [$lot($plain, $locationB, 1, null)->id],
    ];
    $lot($plain, $locationA, 5, null, 0);
    ksort($groups);

    $ids = [];
    $cursor = null;
    do {
        $page = $this->getJson("/v1/inventory/stocks?item_id[]={$expirable->id}&item_id[]={$plain->id}&location_id[]={$locationA->id}&location_id[]={$locationB->id}&sort_by=deduction&per_page=2".($cursor ? "&cursor={$cursor}" : ''))->assertOk();
        $ids = [...$ids, ...array_column($page->json('data'), 'id')];
        $cursor = $page->json('meta.next_cursor');
    } while ($cursor !== null);

    expect($ids)->toBe(array_merge(...array_values($groups)));
});

it('lists only the lots with stock left, or only the empty ones', function (): void {
    $item = InventoryItem::factory()->create(['base_unit_code' => $this->unit->code]);
    $location = InventoryLocation::factory()->create();
    $open = InventoryStock::factory()->for($item, 'item')->for($location, 'location')->create(['base_unit_code' => $this->unit->code, 'currency_code' => $this->currency->code, 'quantity' => 5, 'remaining' => 5]);
    $empty = InventoryStock::factory()->for($item, 'item')->for($location, 'location')->create(['base_unit_code' => $this->unit->code, 'currency_code' => $this->currency->code, 'quantity' => 5, 'remaining' => 0]);

    $this->getJson("/v1/inventory/stocks?item_id[]={$item->id}&has_remaining=1")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $open->id);
    $this->getJson("/v1/inventory/stocks?item_id[]={$item->id}&has_remaining=0")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $empty->id);
    $this->getJson("/v1/inventory/stocks?item_id[]={$item->id}&sort_by=deduction")->assertOk()->assertJsonCount(1, 'data');
});

it('shows the blocked goods of a lot, counted in its goods on hand and its value', function (): void {
    $item = InventoryItem::factory()->create(['base_unit_code' => $this->unit->code]);
    $location = InventoryLocation::factory()->create();
    $blocked = InventoryStock::factory()->for($item, 'item')->for($location, 'location')->create(['base_unit_code' => $this->unit->code, 'currency_code' => $this->currency->code, 'quantity' => 5, 'remaining' => 0, 'blocked' => 3, 'unit_cost' => 100, 'total_cost' => 502]);
    $empty = InventoryStock::factory()->for($item, 'item')->for($location, 'location')->create(['base_unit_code' => $this->unit->code, 'currency_code' => $this->currency->code, 'quantity' => 5, 'remaining' => 0]);
    $amount = fn (int $minor): string => app(MasterInterface::class)->fromMinor((string) $minor, $this->currency->code);

    $this->getJson("/v1/inventory/stocks?item_id[]={$item->id}&has_on_hand=1")->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $blocked->id)
        ->assertJsonPath('data.0.remaining', 0)
        ->assertJsonPath('data.0.blocked', 3)
        ->assertJsonPath('data.0.on_hand', 3)
        ->assertJsonPath('data.0.total_cost', $amount(502))
        ->assertJsonPath('data.0.on_hand_cost', $amount(302));
    $this->getJson("/v1/inventory/stocks?item_id[]={$item->id}&has_on_hand=0")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $empty->id);
    $this->getJson("/v1/inventory/stocks?item_id[]={$item->id}&has_remaining=1")->assertOk()->assertJsonCount(0, 'data');
    $this->getJson("/v1/inventory/stocks/summary?item_id[]={$item->id}")->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.remaining', 0)
        ->assertJsonPath('data.0.blocked', 3)
        ->assertJsonPath('data.0.on_hand', 3)
        ->assertJsonPath('data.0.total_value', $amount(302));
});

it('returns stock summary and expiring lots with pagination metadata', function (): void {
    $itemA = InventoryItem::factory()->create([
        'base_unit_code' => $this->unit->code,
        'sku'            => 'ITEM-A',
        'is_expirable'   => true,
    ]);
    $itemB = InventoryItem::factory()->create([
        'base_unit_code' => $this->unit->code,
        'sku'            => 'ITEM-B',
    ]);
    $locationA = InventoryLocation::factory()->create();
    $locationB = InventoryLocation::factory()->create();

    $expiringLot = InventoryStock::factory()->for($itemA, 'item')->for($locationA, 'location')->create([
        'base_unit_code'  => $this->unit->code,
        'currency_code'   => $this->currency->code,
        'quantity'        => 70,
        'remaining'       => 70,
        'unit_cost'       => 100,
        'expiration_date' => today()->addDays(4),
    ]);

    InventoryStock::factory()->for($itemA, 'item')->for($locationA, 'location')->create([
        'base_unit_code' => $this->unit->code,
        'currency_code'  => $this->currency->code,
        'quantity'       => 30,
        'remaining'      => 30,
        'unit_cost'      => 200,
    ]);

    InventoryStock::factory()->for($itemB, 'item')->for($locationA, 'location')->create([
        'base_unit_code'  => $this->unit->code,
        'currency_code'   => $this->currency->code,
        'quantity'        => 90,
        'remaining'       => 90,
        'expiration_date' => today()->addDays(2),
    ]);

    InventoryStock::factory()->for($itemA, 'item')->for($locationB, 'location')->create([
        'base_unit_code' => $this->unit->code,
        'currency_code'  => $this->currency->code,
        'quantity'       => 30,
        'remaining'      => 30,
    ]);

    $this->getJson("/v1/inventory/stocks/summary?per_page=1&location_id[]={$locationA->id}")
        ->assertOk()
        ->assertJsonPath('meta.per_page', 1)
        ->assertJsonStructure(['meta' => ['per_page', 'next_cursor', 'prev_cursor']])
        ->assertJsonCount(1, 'data');

    $this->getJson("/v1/inventory/stocks/summary?item_id[]={$itemA->id}&location_id[]={$locationA->id}")
        ->assertOk()
        ->assertJsonPath('data.0.item_id', $itemA->id)
        ->assertJsonPath('data.0.location_id', $locationA->id)
        ->assertJsonPath('data.0.remaining', 100)
        ->assertJsonPath('data.0.base_unit_code', $this->unit->code)
        ->assertJsonPath('data.0.total_value', '130.00')
        ->assertJsonPath('data.0.currency_code', $this->currency->code);

    $this->getJson("/v1/inventory/stocks?item_id={$itemA->id}&location_id={$locationA->id}")
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.item_id', $itemA->id)
        ->assertJsonPath('data.0.location_id', $locationA->id)
        ->assertJsonFragment(['id' => $expiringLot->id]);

    $this->getJson('/v1/inventory/stocks?expiring_within_days=7')
        ->assertOk()
        ->assertJsonStructure(['meta' => ['per_page', 'next_cursor', 'prev_cursor']])
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $expiringLot->id)
        ->assertJsonPath('data.0.item_id', $itemA->id)
        ->assertJsonPath('data.0.location_id', $locationA->id)
        ->assertJsonPath('data.0.remaining', 70)
        ->assertJsonPath('data.0.base_unit_code', $this->unit->code)
        ->assertJsonPath('data.0.unit_cost', '1.00')
        ->assertJsonPath('data.0.total_cost', '70.00')
        ->assertJsonPath('data.0.days_remaining', 4);
});

it('updates stock metadata without a body unless the client asks for the stock', function (): void {
    $item = InventoryItem::factory()->create(['base_unit_code' => $this->unit->code]);
    $location = InventoryLocation::factory()->create();
    $stock = InventoryStock::factory()->for($item, 'item')->for($location, 'location')->create([
        'base_unit_code' => $this->unit->code,
        'currency_code'  => $this->currency->code,
        'unit_cost'      => 250,
        'quantity'       => 10,
        'remaining'      => 10,
    ]);
    app(UnitCache::class)->rewarmUnits();

    $this->patchJson("/v1/inventory/stocks/{$stock->id}", ['metadata' => ['lot_number' => 'LOT-1']])
        ->assertNoContent();

    expect($stock->refresh()->metadata)->toBe(['lot_number' => 'LOT-1']);

    $this->patchJson("/v1/inventory/stocks/{$stock->id}?response=resource&fields=metadata,unit_cost&include=unit(code),currency(code)", [
        'metadata' => ['lot_number' => 'LOT-2'],
    ])
        ->assertOk()
        ->assertExactJson(['data' => [
            'id'        => $stock->id,
            'unit_cost' => '2.50',
            'metadata'  => ['lot_number' => 'LOT-2'],
            'unit'      => ['id' => $this->unit->id, 'code' => $this->unit->code],
            'currency'  => ['id' => $this->currency->id, 'code' => $this->currency->code],
        ]]);
});

it('completes or corrects the expiration of a lot, with who and when', function (): void {
    $item = InventoryItem::factory()->create(['base_unit_code' => $this->unit->code, 'is_expirable' => true]);
    $stock = InventoryStock::factory()->for($item, 'item')->create(['base_unit_code' => $this->unit->code, 'currency_code' => $this->currency->code]);
    $uri = "/v1/inventory/stocks/{$stock->id}/expiration";

    $this->travelTo('2027-01-01 10:00:00');
    $this->patchJson("{$uri}?response=resource&fields=expiration_date,expiration_unknown,expiration_changed_by", ['expiration_date' => '2027-01-31'])
        ->assertOk()
        ->assertExactJson(['data' => [
            'id'                    => $stock->id,
            'expiration_date'       => '2027-01-31',
            'expiration_unknown'    => false,
            'expiration_changed_by' => authContext()->memberRole()->id,
        ]]);

    $this->travelTo('2027-01-02 10:00:00');
    $this->patchJson($uri, ['expiration_date' => '2027-01-31'])->assertNoContent();
    expect($stock->refresh()->expiration_changed_at->toDateString())->toBe('2027-01-01');

    $this->patchJson($uri, ['expiration_unknown' => true])->assertNoContent();
    expect($stock->refresh()->expiration_date)->toBeNull()
        ->and($stock->expiration_changed_at->toDateString())->toBe('2027-01-02');
});

it('refuses a lot expiration that says nothing or that its item does not take', function (bool $isExpirable, array $payload, string $field): void {
    $item = InventoryItem::factory()->create(['base_unit_code' => $this->unit->code, 'is_expirable' => $isExpirable]);
    $stock = InventoryStock::factory()->for($item, 'item')->create(['base_unit_code' => $this->unit->code, 'currency_code' => $this->currency->code]);

    $this->patchJson("/v1/inventory/stocks/{$stock->id}/expiration", $payload)
        ->assertUnprocessable()
        ->assertJsonValidationErrors($field);

    expect($stock->refresh()->expiration_changed_at)->toBeNull();
})->with([
    'nothing said'               => [true, ['expiration_date' => null], 'expiration_date'],
    'a date and unknown'         => [true, ['expiration_date' => '2027-01-31', 'expiration_unknown' => true], 'expiration_unknown'],
    'an instant'                 => [true, ['expiration_date' => '2027-01-31T10:00:00Z'], 'expiration_date'],
    'an item that never expires' => [false, ['expiration_date' => '2027-01-31'], 'expiration_date'],
]);

it('protects the expiration of a lot with the stock update permission', function (): void {
    $item = InventoryItem::factory()->create(['base_unit_code' => $this->unit->code]);
    $stock = InventoryStock::factory()->for($item, 'item')->create();
    authContext()->memberRole()->role->revokePermission('inventory_stock.update');

    $this->patchJson("/v1/inventory/stocks/{$stock->id}/expiration", ['expiration_date' => '2027-01-31'])->assertForbidden();
});

it('lists the lots whose expiration is unknown, leaving out items that never expire', function (): void {
    $expirable = InventoryItem::factory()->create(['base_unit_code' => $this->unit->code, 'is_expirable' => true]);
    $plain = InventoryItem::factory()->create(['base_unit_code' => $this->unit->code]);
    $lot = fn (InventoryItem $item, ?string $date): InventoryStock => InventoryStock::factory()->for($item, 'item')->create([
        'base_unit_code'  => $this->unit->code,
        'currency_code'   => $this->currency->code,
        'expiration_date' => $date,
    ]);
    $unknown = $lot($expirable, null);
    $dated = $lot($expirable, '2027-01-31');
    $keptDate = $lot($plain, '2027-01-31');
    $undated = $lot($plain, null);

    $this->getJson('/v1/inventory/stocks?expiration_unknown=1&fields=expiration_unknown')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0', ['id' => $unknown->id, 'expiration_unknown' => true]);

    $others = $this->getJson('/v1/inventory/stocks?expiration_unknown=0&fields=days_remaining,expiration_unknown')->assertOk()->json('data');
    expect(array_column($others, 'id'))->toEqualCanonicalizing([$dated->id, $keptDate->id, $undated->id])
        ->and(collect($others)->firstWhere('id', $keptDate->id)['days_remaining'])->toBeNull()
        ->and(array_unique(array_column($others, 'expiration_unknown')))->toBe([false]);
});

it('validates expiring stock filters', function (): void {
    $this->getJson('/v1/inventory/stocks?expiring_within_days=0')
        ->assertUnprocessable()
        ->assertJsonValidationErrors('expiring_within_days');
});

it('does not expose the removed standalone value endpoints', function (): void {
    $item = InventoryItem::factory()->create(['base_unit_code' => $this->unit->code]);
    $location = InventoryLocation::factory()->create();

    $this->getJson("/v1/inventory/items/{$item->id}/value")->assertNotFound();
    $this->getJson("/v1/inventory/locations/{$location->id}/value")->assertNotFound();
});

it('does not expose inventory item and location registry endpoints', function (): void {
    $variant = $this->createTestMaterial();
    $item = InventoryItem::factory()->create([
        'itemable_type'  => $variant->getMorphClass(),
        'itemable_id'    => $variant->id,
        'sku'            => $variant->sku,
        'base_unit_code' => $this->unit->code,
    ]);

    $org = $this->createTestWarehouse();
    $location = InventoryLocation::factory()->create([
        'external_type' => $org->getMorphClass(),
        'external_id'   => $org->id,
    ]);
    $stock = InventoryStock::factory()->for($item, 'item')->for($location, 'location')->create([
        'base_unit_code' => $this->unit->code,
        'currency_code'  => $this->currency->code,
    ]);

    $this->getJson('/v1/inventory/items')->assertNotFound();
    $this->getJson("/v1/inventory/items/{$item->id}")->assertNotFound();
    $this->getJson('/v1/inventory/locations')->assertNotFound();
    $this->getJson("/v1/inventory/locations/{$location->id}")->assertNotFound();
});

it('lists every movement of one transaction or of one stock lot', function (): void {
    $item = InventoryItem::factory()->create(['base_unit_code' => $this->unit->code]);
    $location = InventoryLocation::factory()->create();
    $record = fn (TransactionType $transactionType, MovementType $movementType, int $quantity): InventoryTransaction => $this->inventoryService->recordTransaction([
        'reference_type'   => 'stock_count',
        'reference_id'     => Str::uuid7()->toString(),
        'idempotency_key'  => fake()->uuid(),
        'transaction_type' => $transactionType->value,
        'movements'        => [[
            'item_id'       => $item->id,
            'location_id'   => $location->id,
            'type'          => $movementType->value,
            'quantity'      => $quantity,
            'unit_code'     => $this->unit->code,
            'total_cost'    => $movementType === MovementType::In ? 10.00 : null,
            'currency_code' => $movementType === MovementType::In ? $this->currency->code : null,
        ]],
    ]);
    $firstIn = $record(TransactionType::In, MovementType::In, 10);
    $record(TransactionType::In, MovementType::In, 10);
    // 15 units leave the first lot whole and 5 of the second: one movement per lot
    $out = $record(TransactionType::Out, MovementType::Out, 15);
    $firstLotId = InventoryMovement::query()->where('transaction_id', $firstIn->id)->value('stock_id');

    $this->getJson("/v1/inventory/movements?transaction_id={$out->id}")
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.transaction_id', $out->id)
        ->assertJsonPath('data.1.transaction_id', $out->id);
    $this->getJson("/v1/inventory/movements?stock_id={$firstLotId}")
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.stock_id', $firstLotId)
        ->assertJsonPath('data.1.stock_id', $firstLotId);
    $this->getJson('/v1/inventory/movements?transaction_id=not-a-uuid&stock_id=not-a-uuid')
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['transaction_id', 'stock_id']);
});

it('returns movements filtered by item, location, and transaction reference plus transaction details', function (): void {
    $item = InventoryItem::factory()->create([
        'base_unit_code' => $this->unit->code,
    ]);
    $location = InventoryLocation::factory()->create();

    $purchaseReferenceId = Str::uuid7()->toString();
    $saleReferenceId = Str::uuid7()->toString();

    $inTransaction = $this->inventoryService->recordTransaction([
        'reference_type'   => 'purchase_order',
        'idempotency_key'  => fake()->uuid(),
        'reference_id'     => $purchaseReferenceId,
        'transaction_type' => TransactionType::In->value,
        'movements'        => [[
            'item_id'       => $item->id,
            'location_id'   => $location->id,
            'type'          => MovementType::In->value,
            'quantity'      => 100,
            'unit_code'     => $this->unit->code,
            'total_cost'    => 450.00,
            'currency_code' => $this->currency->code,
            'metadata'      => ['batch' => 'IN-001'],
        ]],
    ]);

    $outTransaction = $this->inventoryService->recordTransaction([
        'reference_type'   => 'sale_order',
        'idempotency_key'  => fake()->uuid(),
        'reference_id'     => $saleReferenceId,
        'transaction_type' => TransactionType::Out->value,
        'movements'        => [[
            'item_id'     => $item->id,
            'location_id' => $location->id,
            'type'        => MovementType::Out->value,
            'quantity'    => 35,
            'unit_code'   => $this->unit->code,
        ]],
    ]);

    $this->getJson("/v1/inventory/movements?item_id[]={$item->id}&location_id[]={$location->id}&movement_type=out&reference_type=sale_order&reference_id={$saleReferenceId}")
        ->assertOk()
        ->assertJsonStructure(['meta' => ['per_page', 'next_cursor', 'prev_cursor']])
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.transaction_id', $outTransaction->id)
        ->assertJsonPath('data.0.movement_type', MovementType::Out->value)
        ->assertJsonPath('data.0.quantity', 35)
        ->assertJsonPath('data.0.base_unit_code', $this->unit->code);

    $this->getJson("/v1/inventory/movements?location_id[]={$location->id}")
        ->assertOk()
        ->assertJsonStructure(['meta' => ['per_page', 'next_cursor', 'prev_cursor']])
        ->assertJsonCount(2, 'data');

    $this->getJson("/v1/inventory/transactions/{$inTransaction->id}?include=movements,movements.stock")
        ->assertOk()
        ->assertJsonPath('data.id', $inTransaction->id)
        ->assertJsonPath('data.transaction_type', TransactionType::In->value)
        ->assertJsonPath('data.movements.0.transaction_id', $inTransaction->id)
        ->assertJsonPath('data.movements.0.base_unit_code', $this->unit->code)
        ->assertJsonPath('data.movements.0.total_cost', '450.00')
        ->assertJsonPath('data.movements.0.stock.base_unit_code', $this->unit->code)
        ->assertJsonPath('data.movements.0.stock.unit_cost', '4.50')
        ->assertJsonPath('data.movements.0.metadata.batch', 'IN-001');

    $this->getJson("/v1/inventory/transactions?per_page=1&reference_type=purchase_order&reference_id[]={$purchaseReferenceId}")
        ->assertOk()
        ->assertJsonPath('meta.per_page', 1)
        ->assertJsonStructure(['meta' => ['per_page', 'next_cursor', 'prev_cursor']])
        ->assertJsonPath('data.0.id', $inTransaction->id)
        ->assertJsonPath('data.0.reference_type', 'purchase_order')
        ->assertJsonPath('data.0.reference_id', $purchaseReferenceId);

    $this->getJson("/v1/inventory/transactions?ids[]={$outTransaction->id}")
        ->assertOk()
        ->assertJsonPath('data.0.id', $outTransaction->id);
});
