<?php

declare(strict_types=1);

namespace Lahatre\Inventory\Tests\Feature\Inventory;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Lahatre\Inventory\Enums\DeductionStrategy;
use Lahatre\Inventory\Enums\TransactionType;
use Lahatre\Inventory\Exceptions\AdjustmentAverageCostUnavailableException;
use Lahatre\Inventory\Exceptions\AdjustmentNoOpException;
use Lahatre\Inventory\Exceptions\AdjustmentStockChangedException;
use Lahatre\Inventory\Exceptions\InsufficientStockException;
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

    // Setup Master Data
    $this->currency = Currency::factory()->create();
    currentTestCase()->configureInventoryCurrency($this->currency->code);
    $this->group = UnitGroup::factory()->create();
    $this->unit = Unit::factory()->create(['ratio' => 1, 'group_id' => $this->group->id]);

    // Setup Inventory Data
    $this->item = InventoryItem::factory()->create(['base_unit_code' => $this->unit->code, 'deduction_strategy' => DeductionStrategy::Fifo]);
    $this->location = InventoryLocation::factory()->create();

    $this->lot = fn (int $quantity, int $unitCost = 100): InventoryStock => InventoryStock::factory()
        ->for($this->item, 'item')->for($this->location, 'location')->create([
            'quantity'       => $quantity,
            'remaining'      => $quantity,
            'unit_cost'      => $unitCost,
            'currency_code'  => $this->currency->code,
            'base_unit_code' => $this->unit->code,
        ]);

    $this->adjust = fn (array $movement): InventoryTransaction => $this->service->recordTransaction([
        'reference_type'   => 'stock_take',
        'idempotency_key'  => fake()->uuid(),
        'reference_id'     => Str::uuid7()->toString(),
        'transaction_type' => TransactionType::Adjustment->value,
        'movements'        => [$movement + [
            'item_id'     => $this->item->id,
            'location_id' => $this->location->id,
            'unit_code'   => $this->unit->code,
        ]],
    ]);
});

it('successfully processes an adjustment UP transaction', function (): void {
    // GIVEN there is a stock of 50
    InventoryStock::factory()->for($this->item, 'item')->for($this->location, 'location')->create([
        'quantity'      => 50,
        'remaining'     => 50,
        'unit_cost'     => 1200,
        'currency_code' => $this->currency->code,
        'metadata'      => ['source' => 'original'],
    ]);

    // WHEN we adjust the quantity to 80
    $payload = [
        'reference_type'   => 'stock_take',
        'idempotency_key'  => fake()->uuid(),
        'reference_id'     => Str::uuid7()->toString(),
        'transaction_type' => TransactionType::Adjustment->value,
        'movements'        => [
            [
                'item_id'        => $this->item->id,
                'location_id'    => $this->location->id,
                'quantity'       => 80,
                'unit_code'      => $this->unit->code,
                'stock_metadata' => ['batch' => 'ADJ-LOT-1'],
            ],
        ],
    ];

    $this->service->recordTransaction($payload);

    // THEN a new stock lot of 30 should use the existing average cost.
    $this->assertDatabaseCount('inventory_stocks', 2);
    $this->assertDatabaseHas('inventory_stocks', ['quantity' => 30, 'remaining' => 30, 'unit_cost' => 1200, 'total_cost' => 36000, 'on_hand_cost' => 36000]);
    expect(InventoryStock::query()->where('quantity', 30)->firstOrFail()->metadata)
        ->toBe(['batch' => 'ADJ-LOT-1']);

    // AND total stock should be 80
    expect((float) $this->location->stocks()->sum('remaining'))->toEqual(80.0);
});

it('uses the functional currency average for an adjustment', function (): void {
    InventoryStock::factory()->for($this->item, 'item')->for($this->location, 'location')->create([
        'quantity'      => 50,
        'remaining'     => 50,
        'unit_cost'     => 1000,
        'currency_code' => $this->currency->code,
    ]);
    InventoryStock::factory()->for($this->item, 'item')->for($this->location, 'location')->create([
        'quantity'      => 50,
        'remaining'     => 50,
        'unit_cost'     => 2000,
        'currency_code' => $this->currency->code,
    ]);

    $this->service->recordTransaction([
        'reference_type'   => 'stock_take',
        'idempotency_key'  => fake()->uuid(),
        'reference_id'     => Str::uuid7()->toString(),
        'transaction_type' => TransactionType::Adjustment->value,
        'movements'        => [[
            'item_id'     => $this->item->id,
            'location_id' => $this->location->id,
            'quantity'    => 120,
            'unit_code'   => $this->unit->code,
        ]],
    ]);

    $this->assertDatabaseHas('inventory_stocks', [
        'quantity'      => 20,
        'unit_cost'     => 1500,
        'currency_code' => $this->currency->code,
    ]);
});

it('uses the exact remaining value and rounds the added cost down', function (): void {
    InventoryStock::factory()->for($this->item, 'item')->for($this->location, 'location')->create([
        'quantity'      => 3,
        'remaining'     => 3,
        'unit_cost'     => 3333,
        'total_cost'    => 10001,
        'currency_code' => $this->currency->code,
    ]);

    $this->service->recordTransaction([
        'reference_type'   => 'stock_take',
        'idempotency_key'  => fake()->uuid(),
        'reference_id'     => Str::uuid7()->toString(),
        'transaction_type' => TransactionType::Adjustment->value,
        'movements'        => [[
            'item_id'     => $this->item->id,
            'location_id' => $this->location->id,
            'quantity'    => 5,
            'unit_code'   => $this->unit->code,
        ]],
    ]);

    $this->assertDatabaseHas('inventory_stocks', [
        'quantity'     => 2,
        'unit_cost'    => 3333,
        'total_cost'   => 6667,
        'on_hand_cost' => 6667,
    ]);
    $this->assertDatabaseHas('inventory_movements', [
        'movement_type' => 'in',
        'quantity'      => 2,
        'total_cost'    => 6667,
    ]);
});

it('rejects a positive adjustment when no stock exists for the functional currency', function (): void {
    expect(fn () => $this->service->recordTransaction([
        'reference_type'   => 'stock_take',
        'idempotency_key'  => fake()->uuid(),
        'reference_id'     => Str::uuid7()->toString(),
        'transaction_type' => TransactionType::Adjustment->value,
        'movements'        => [[
            'item_id'     => $this->item->id,
            'location_id' => $this->location->id,
            'quantity'    => 10,
            'unit_code'   => $this->unit->code,
        ]],
    ]))->toThrow(AdjustmentAverageCostUnavailableException::class);
});

it('does not require a currency for a positive adjustment', function (): void {
    InventoryStock::factory()->for($this->item, 'item')->for($this->location, 'location')->create([
        'quantity'      => 50,
        'remaining'     => 50,
        'unit_cost'     => 1200,
        'currency_code' => $this->currency->code,
    ]);

    $this->service->recordTransaction([
        'reference_type'   => 'stock_take',
        'idempotency_key'  => fake()->uuid(),
        'reference_id'     => Str::uuid7()->toString(),
        'transaction_type' => TransactionType::Adjustment->value,
        'movements'        => [[
            'item_id'     => $this->item->id,
            'location_id' => $this->location->id,
            'quantity'    => 60,
            'unit_code'   => $this->unit->code,
        ]],
    ]);

    $this->assertDatabaseHas('inventory_stocks', [
        'quantity'      => 10,
        'unit_cost'     => 1200,
        'currency_code' => $this->currency->code,
    ]);
});

it('successfully processes an adjustment DOWN transaction', function (): void {
    // GIVEN there is a stock of 50
    $stock = InventoryStock::factory()->for($this->item, 'item')->for($this->location, 'location')->create([
        'quantity'  => 50,
        'remaining' => 50,
        'metadata'  => ['source' => 'original'],
    ]);

    // WHEN we adjust the quantity to 20
    $payload = [
        'reference_type'   => 'stock_take',
        'idempotency_key'  => fake()->uuid(),
        'reference_id'     => Str::uuid7()->toString(),
        'transaction_type' => TransactionType::Adjustment->value,
        'movements'        => [
            [
                'item_id'        => $this->item->id,
                'location_id'    => $this->location->id,
                'quantity'       => 20,
                'unit_code'      => $this->unit->code,
                'stock_metadata' => ['source' => 'ignored'],
            ],
        ],
    ];

    $this->service->recordTransaction($payload);

    // THEN total stock should be 20
    expect((float) $this->location->stocks()->sum('remaining'))->toEqual(20.0);
    expect($stock->refresh()->metadata)->toBe(['source' => 'original']);
    expect($stock->movements()->where('movement_type', 'out')->latest('created_at')->firstOrFail()->currency_code)
        ->toBe($stock->currency_code);
});

it('fails an adjustment if target quantity is the same as current stock', function (): void {
    // GIVEN there is a stock of 50
    InventoryStock::factory()->for($this->item, 'item')->for($this->location, 'location')->create(['quantity' => 50, 'remaining' => 50]);

    // WHEN we adjust the quantity to 50
    $payload = [
        'reference_type'   => 'stock_take',
        'idempotency_key'  => fake()->uuid(),
        'reference_id'     => Str::uuid7()->toString(),
        'transaction_type' => TransactionType::Adjustment->value,
        'movements'        => [
            ['item_id' => $this->item->id, 'location_id' => $this->location->id, 'quantity' => 50, 'unit_code' => $this->unit->code],
        ],
    ];

    $this->service->recordTransaction($payload);
})->throws(AdjustmentNoOpException::class, 'The target quantity is already the current stock.');

it('reports the actual reduction when selected manual lots are insufficient', function (): void {
    $selectedStock = InventoryStock::factory()
        ->for($this->item, 'item')
        ->for($this->location, 'location')
        ->create(['quantity' => 5, 'remaining' => 5]);
    $otherStock = InventoryStock::factory()
        ->for($this->item, 'item')
        ->for($this->location, 'location')
        ->create(['quantity' => 5, 'remaining' => 5]);

    expect(fn () => $this->service->recordTransaction([
        'reference_type'   => 'stock_take',
        'idempotency_key'  => fake()->uuid(),
        'reference_id'     => Str::uuid7()->toString(),
        'transaction_type' => TransactionType::Adjustment->value,
        'movements'        => [[
            'item_id'     => $this->item->id,
            'location_id' => $this->location->id,
            'quantity'    => 1,
            'unit_code'   => $this->unit->code,
            'strategy'    => DeductionStrategy::Manual->value,
            'stock_ids'   => [$selectedStock->id],
        ]],
    ]))->toThrow(InsufficientStockException::class, 'Requested: 9');

    expect($selectedStock->refresh()->remaining)->toBe(5)
        ->and($otherStock->refresh()->remaining)->toBe(5);
});

it('fails an adjustment for the same item and location in one transaction', function (): void {
    $payload = [
        'reference_type'   => 'stock_take',
        'idempotency_key'  => fake()->uuid(),
        'reference_id'     => Str::uuid7()->toString(),
        'transaction_type' => TransactionType::Adjustment->value,
        'movements'        => [
            ['item_id' => $this->item->id, 'location_id' => $this->location->id, 'quantity' => 50, 'unit_code' => $this->unit->code],
            ['item_id' => $this->item->id, 'location_id' => $this->location->id, 'quantity' => 60, 'unit_code' => $this->unit->code],
        ],
    ];

    $this->service->recordTransaction($payload);
})->throws(ValidationException::class, 'For Adjustment transactions, the same item cannot appear multiple times for the same location.');

it('empties a location when there is nothing left', function (): void {
    $lot = ($this->lot)(5, 200);

    $transaction = ($this->adjust)(['quantity' => 0]);

    expect($lot->refresh()->only(['remaining', 'on_hand_cost']))->toBe(['remaining' => 0, 'on_hand_cost' => 0])
        ->and($transaction->movements->sole()->total_cost)->toBe(1000);
});

it('takes the cost given for goods found where there are none', function (string $cost, int $stored): void {
    $transaction = ($this->adjust)(['quantity' => 3, 'total_cost' => $cost, 'currency_code' => $this->currency->code]);

    $lot = InventoryStock::query()->sole();

    expect($lot->only(['quantity', 'remaining', 'total_cost', 'on_hand_cost', 'currency_code']))->toBe([
        'quantity' => 3, 'remaining' => 3, 'total_cost' => $stored, 'on_hand_cost' => $stored, 'currency_code' => $this->currency->code,
    ])
        ->and($lot->cost_breakdown)->toEqual([['family' => 'base', 'amount' => $stored]])
        ->and($transaction->movements->sole()->total_cost)->toBe($stored);
})->with([
    'a cost'     => ['10.00', 1000],
    'an unknown' => ['0', 0],
]);

it('refuses a cost the goods would not take', function (int $quantity): void {
    ($this->lot)(10);

    expect(fn () => ($this->adjust)(['quantity' => $quantity, 'total_cost' => '10', 'currency_code' => $this->currency->code]))
        ->toThrow(ValidationException::class, __('inventory::validation.adjustment_total_cost_prohibited'));
})->with(['an increase priced at the average' => 12, 'a decrease' => 8]);

it('requires the currency of the cost given', function (): void {
    expect(fn () => ($this->adjust)(['quantity' => 3, 'total_cost' => '10']))
        ->toThrow(ValidationException::class, __('inventory::validation.adjustment_currency_code_required'));
});

it('refuses to adjust a stock that is no longer the one expected', function (): void {
    ($this->lot)(9);

    try {
        ($this->adjust)(['quantity' => 12, 'expected_quantity' => 10]);
        $this->fail('The adjustment should have been refused.');
    } catch (AdjustmentStockChangedException $exception) {
        expect($exception->context())->toMatchArray(['expected' => '10', 'on_hand' => '9', 'unit_code' => $this->unit->code]);
    }

    expect(InventoryStock::query()->sum('remaining'))->toEqual(9);

    ($this->adjust)(['quantity' => 12, 'expected_quantity' => 9]);

    expect(InventoryStock::query()->sum('remaining'))->toEqual(12);
});

it('asks for the lots of an item taken by hand only when goods leave', function (): void {
    $this->item->update(['deduction_strategy' => DeductionStrategy::Manual]);
    $lot = ($this->lot)(5);

    ($this->adjust)(['quantity' => 7]);
    expect(InventoryStock::query()->sum('remaining'))->toEqual(7)
        ->and(fn () => ($this->adjust)(['quantity' => 4]))->toThrow(ValidationException::class, __('inventory::validation.manual_stock_ids_required'));

    ($this->adjust)(['quantity' => 4, 'stock_ids' => [$lot->id]]);
    expect($lot->refresh()->remaining)->toBe(2);
});

it('refuses the lots of another item', function (): void {
    ($this->lot)(5);
    $other = InventoryStock::factory()
        ->for(InventoryItem::factory()->create(['base_unit_code' => $this->unit->code]), 'item')
        ->for($this->location, 'location')
        ->create(['currency_code' => $this->currency->code, 'base_unit_code' => $this->unit->code]);

    expect(fn () => ($this->adjust)(['quantity' => 4, 'strategy' => DeductionStrategy::Manual->value, 'stock_ids' => [$other->id]]))
        ->toThrow(ValidationException::class, __('inventory::validation.stock_id_wrong_scope', ['stock_id' => $other->id]));
});

it('waits for the other adjustments of the location before reading its stock', function (): void {
    ($this->lot)(10);
    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = $query->sql.' '.implode(',', array_filter($query->bindings, is_string(...)));
    });

    ($this->adjust)(['quantity' => 12]);

    $position = fn (string $text): int|false => array_find_key($queries, fn (string $query): bool => str_contains($query, $text)) ?? false;

    expect($position("inventory.adjustment:{$this->location->id}"))->toBeInt()
        ->toBeLessThan($position('from "inventory_stocks"'));
});

it('reads and holds the goods on hand, blocked ones included, by location and item', function (): void {
    ($this->lot)(10);
    ($this->lot)(5)->update(['remaining' => 2, 'blocked' => 3]);
    $empty = InventoryItem::factory()->create(['base_unit_code' => $this->unit->code]);

    expect($this->service->lockOnHand([$this->location->id => [$this->item->id, $empty->id]]))
        ->toBe([$this->location->id => [$this->item->id => 15]])
        ->and($this->service->lockOnHand([]))->toBe([]);
});
