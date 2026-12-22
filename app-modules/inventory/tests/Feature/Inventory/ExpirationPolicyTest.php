<?php

declare(strict_types=1);

namespace Lahatre\Inventory\Tests\Feature\Inventory;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Lahatre\Inventory\Data\InventoryItemConfigurationData;
use Lahatre\Inventory\Enums\DeductionStrategy;
use Lahatre\Inventory\Enums\MovementType;
use Lahatre\Inventory\Enums\TransactionType;
use Lahatre\Inventory\Models\InventoryItem;
use Lahatre\Inventory\Models\InventoryLocation;
use Lahatre\Inventory\Models\InventoryStock;
use Lahatre\Inventory\Models\InventoryTransaction;
use Lahatre\Inventory\Services\InventoryService;
use Lahatre\Inventory\Tests\Concerns\InteractsWithInventoryTestFixtures;
use Lahatre\Master\Models\Currency;
use Lahatre\Master\Models\Unit;
use Lahatre\Master\Models\UnitGroup;

uses(RefreshDatabase::class, InteractsWithInventoryTestFixtures::class);

beforeEach(function (): void {
    $this->ensureInventoryTestTables();
    $this->service = app(InventoryService::class);
    $this->currency = Currency::factory()->create();
    currentTestCase()->configureInventoryCurrency($this->currency->code);
    $this->group = UnitGroup::factory()->create();
    $this->unit = Unit::factory()->create(['ratio' => 1, 'group_id' => $this->group->id]);
    $this->location = InventoryLocation::factory()->create();
});

function expirationPayload(array $movement, string $type = 'in'): array
{
    return [
        'reference_type'   => 'test',
        'idempotency_key'  => fake()->uuid(),
        'reference_id'     => Str::uuid7()->toString(),
        'transaction_type' => $type,
        'movements'        => [$movement],
    ];
}

it('requires expiration dates for inbound movements of expirable items', function (): void {
    $item = InventoryItem::factory()->create([
        'base_unit_code' => $this->unit->code,
        'is_expirable'   => true,
    ]);

    expect(fn () => $this->service->recordTransaction(expirationPayload([
        'item_id'       => $item->id,
        'location_id'   => $this->location->id,
        'type'          => MovementType::In->value,
        'quantity'      => 10,
        'unit_code'     => $this->unit->code,
        'total_cost'    => 100,
        'currency_code' => $this->currency->code,
    ])))->toThrow(ValidationException::class, 'expiration date is required');
});

it('does not allow public payloads to bypass expiration validation', function (): void {
    $item = InventoryItem::factory()->create([
        'base_unit_code' => $this->unit->code,
        'is_expirable'   => true,
    ]);

    expect(fn () => $this->service->recordTransaction([
        ...expirationPayload([
            'item_id'       => $item->id,
            'location_id'   => $this->location->id,
            'type'          => MovementType::In->value,
            'quantity'      => 10,
            'unit_code'     => $this->unit->code,
            'total_cost'    => 100,
            'currency_code' => $this->currency->code,
        ]),
        '_allow_legacy_expiration' => true,
    ]))->toThrow(ValidationException::class, 'expiration date is required');
});

it('rejects expiration dates for inbound movements of non-expirable items', function (): void {
    $item = InventoryItem::factory()->create(['base_unit_code' => $this->unit->code]);

    expect(fn () => $this->service->recordTransaction(expirationPayload([
        'item_id'         => $item->id,
        'location_id'     => $this->location->id,
        'type'            => MovementType::In->value,
        'quantity'        => 10,
        'unit_code'       => $this->unit->code,
        'total_cost'      => 100,
        'currency_code'   => $this->currency->code,
        'expiration_date' => today()->addDays(10),
    ])))->toThrow(ValidationException::class, 'prohibited for a non-expirable item');
});

it('uses FEFO automatically for expirable items and puts lots with an unknown date last', function (): void {
    $item = InventoryItem::factory()->create([
        'base_unit_code' => $this->unit->code,
        'is_expirable'   => true,
    ]);
    $later = InventoryStock::factory()->for($item, 'item')->for($this->location, 'location')->create([
        'quantity'        => 10,
        'remaining'       => 10,
        'expiration_date' => today()->addDays(10),
    ]);
    $unknown = InventoryStock::factory()->for($item, 'item')->for($this->location, 'location')->create([
        'quantity'        => 10,
        'remaining'       => 10,
        'expiration_date' => null,
    ]);
    $earlier = InventoryStock::factory()->for($item, 'item')->for($this->location, 'location')->create([
        'quantity'        => 10,
        'remaining'       => 10,
        'expiration_date' => today()->addDays(5),
    ]);

    $this->service->recordTransaction(expirationPayload([
        'item_id'     => $item->id,
        'location_id' => $this->location->id,
        'type'        => MovementType::Out->value,
        'quantity'    => 15,
        'unit_code'   => $this->unit->code,
    ], TransactionType::Out->value));

    expect($earlier->refresh()->remaining)->toBe(0)
        ->and($later->refresh()->remaining)->toBe(5)
        ->and($unknown->refresh()->remaining)->toBe(10);
});

it('rejects incompatible explicit deduction strategies', function (): void {
    $expirable = InventoryItem::factory()->create([
        'base_unit_code' => $this->unit->code,
        'is_expirable'   => true,
    ]);
    $nonExpirable = InventoryItem::factory()->create(['base_unit_code' => $this->unit->code]);

    $base = [
        'location_id' => $this->location->id,
        'type'        => MovementType::Out->value,
        'quantity'    => 1,
        'unit_code'   => $this->unit->code,
        'strategy'    => DeductionStrategy::Fifo->value,
    ];

    expect(fn () => $this->service->recordTransaction(expirationPayload($base + ['item_id' => $expirable->id], TransactionType::Out->value)))
        ->toThrow(ValidationException::class, 'FIFO is not available')
        ->and(fn () => $this->service->recordTransaction(expirationPayload(array_replace($base, [
            'item_id'  => $nonExpirable->id,
            'strategy' => DeductionStrategy::Fefo->value,
        ]), TransactionType::Out->value)))
        ->toThrow(ValidationException::class, 'FEFO is not available');
});

it('takes a lot whose expiration is said to be unknown', function (): void {
    $item = InventoryItem::factory()->create([
        'base_unit_code' => $this->unit->code,
        'is_expirable'   => true,
    ]);
    $movement = [
        'item_id'            => $item->id,
        'location_id'        => $this->location->id,
        'unit_code'          => $this->unit->code,
        'expiration_unknown' => true,
    ];

    $this->service->recordTransaction(expirationPayload($movement + [
        'type'          => MovementType::In->value,
        'quantity'      => 10,
        'total_cost'    => 100,
        'currency_code' => $this->currency->code,
    ]));
    $this->service->recordTransaction(expirationPayload($movement + ['quantity' => 12], TransactionType::Adjustment->value));

    expect(InventoryStock::query()->where('item_id', $item->id)->orderBy('id')->pluck('expiration_date', 'quantity')->all())
        ->toBe([10 => null, 2 => null]);
});

it('refuses an unknown expiration that contradicts the date or the item', function (bool $isExpirable, ?string $date): void {
    $item = InventoryItem::factory()->create([
        'base_unit_code' => $this->unit->code,
        'is_expirable'   => $isExpirable,
    ]);

    $errors = [];
    try {
        $this->service->recordTransaction(expirationPayload([
            'item_id'            => $item->id,
            'location_id'        => $this->location->id,
            'type'               => MovementType::In->value,
            'quantity'           => 10,
            'unit_code'          => $this->unit->code,
            'total_cost'         => 100,
            'currency_code'      => $this->currency->code,
            'expiration_date'    => $date,
            'expiration_unknown' => true,
        ]));
    } catch (ValidationException $exception) {
        $errors = $exception->errors();
    }

    expect(array_keys($errors))->toBe(['movements.0.expiration_unknown'])
        ->and(InventoryTransaction::query()->count())->toBe(0);
})->with([
    'with a date'             => [true, '2027-01-31'],
    'item that never expires' => [false, null],
]);

it('lets an item start or stop expiring while it holds stock, and keeps the dates of its lots', function (bool $becomesExpirable, ?string $date): void {
    $material = $this->createTestMaterial();
    $item = $this->service->createItem($material, new InventoryItemConfigurationData(isExpirable: !$becomesExpirable));
    $stock = InventoryStock::factory()->for($item, 'item')->for($this->location, 'location')->create([
        'remaining'       => 5,
        'expiration_date' => $date,
    ]);

    $this->service->updateItem($material, ['is_expirable' => $becomesExpirable]);

    expect($item->refresh()->is_expirable)->toBe($becomesExpirable)
        ->and($stock->refresh()->expiration_date?->toDateString())->toBe($date)
        ->and(InventoryTransaction::query()->count())->toBe(0);
})->with([
    'starts expiring' => [true, null],
    'stops expiring'  => [false, '2027-01-31'],
]);

it('brings goods back with the date of their lot after their item stopped expiring', function (): void {
    $material = $this->createTestMaterial();
    $item = $this->service->createItem($material, new InventoryItemConfigurationData(isExpirable: true));
    $stock = InventoryStock::factory()->for($item, 'item')->for($this->location, 'location')->create([
        'base_unit_code'  => $item->base_unit_code,
        'currency_code'   => $this->currency->code,
        'quantity'        => 5,
        'remaining'       => 5,
        'expiration_date' => '2027-01-31',
    ]);
    $out = $this->service->recordTransaction(expirationPayload([
        'item_id'     => $item->id,
        'location_id' => $this->location->id,
        'type'        => MovementType::Out->value,
        'quantity'    => 5,
        'unit_code'   => $item->base_unit_code,
    ], TransactionType::Out->value));
    $this->service->updateItem($material, ['is_expirable' => false]);

    $this->service->reverseTransaction($out->id);

    expect(InventoryStock::query()->where('item_id', $item->id)->whereKeyNot($stock->id)->sole()->expiration_date->toDateString())
        ->toBe('2027-01-31');
});

it('brings goods back with the date their lot was corrected to since they left', function (TransactionType $type): void {
    $item = InventoryItem::factory()->create(['base_unit_code' => $this->unit->code, 'is_expirable' => true]);
    $stock = InventoryStock::factory()->for($item, 'item')->for($this->location, 'location')->create([
        'currency_code'   => $this->currency->code,
        'quantity'        => 10,
        'remaining'       => 10,
        'expiration_date' => '2027-01-31',
    ]);
    $transaction = $this->service->recordTransaction(expirationPayload([
        'item_id'     => $item->id,
        'location_id' => $this->location->id,
        'quantity'    => 4,
        'unit_code'   => $this->unit->code,
    ] + ($type === TransactionType::Transfer
        ? ['to_location_id' => InventoryLocation::factory()->create()->id]
        : ['type' => MovementType::Out->value]), $type->value));
    $stock->update(['expiration_date' => '2027-02-28']);

    $this->service->reverseTransaction($transaction->id);

    $returned = InventoryStock::query()
        ->where('item_id', $item->id)
        ->where('location_id', $this->location->id)
        ->whereKeyNot($stock->id)
        ->sole();
    expect($returned->remaining)->toBe(4)
        ->and($returned->expiration_date->toDateString())->toBe('2027-02-28');
})->with([
    'delivery' => TransactionType::Out,
    'transfer' => TransactionType::Transfer,
]);
