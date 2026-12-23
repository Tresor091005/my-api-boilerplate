<?php

declare(strict_types=1);

namespace Lahatre\Inventory\Tests\Feature\Inventory;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Lahatre\Inventory\Enums\DeductionStrategy;
use Lahatre\Inventory\Enums\MovementType;
use Lahatre\Inventory\Enums\TransactionType;
use Lahatre\Inventory\Exceptions\IdempotencyKeyReuseException;
use Lahatre\Inventory\Models\InventoryItem;
use Lahatre\Inventory\Models\InventoryLocation;
use Lahatre\Inventory\Models\InventoryMovement;
use Lahatre\Inventory\Models\InventoryStock;
use Lahatre\Inventory\Models\InventoryTransaction;
use Lahatre\Inventory\Services\InventoryService;
use Lahatre\Inventory\Tests\Concerns\InteractsWithInventoryTestFixtures;
use Lahatre\Master\Models\Currency;
use Lahatre\Master\Models\Unit;
use Lahatre\Master\Models\UnitGroup;
use Lahatre\Organization\Models\ExchangeRate;
use Lahatre\Sentinel\Facades\Sentinel;

uses(RefreshDatabase::class, InteractsWithInventoryTestFixtures::class);

/**
 * @return list<array<string, mixed>>
 */
function yoghurtCost(int $base, int $transport, int $duty, int $vat): array
{
    return [
        ['family' => 'base', 'amount' => $base],
        ['family' => 'charge', 'code' => 'transport', 'amount' => $transport],
        ['family' => 'non_recoverable_tax', 'code' => 'duty', 'amount' => $duty, 'reference' => 'tax-duty'],
        ['family' => 'recoverable_tax', 'code' => 'VAT', 'amount' => $vat, 'reference' => 'tax-vat'],
    ];
}

beforeEach(function (): void {
    $this->ensureInventoryTestTables();
    $this->service = app(InventoryService::class);

    $this->currency = Currency::factory()->create(['precision' => 2]);
    currentTestCase()->configureInventoryCurrency($this->currency->code);
    $this->unit = Unit::factory()->create(['ratio' => 1, 'group_id' => UnitGroup::factory()->create()->id]);
    $this->item = InventoryItem::factory()->create(['base_unit_code' => $this->unit->code, 'deduction_strategy' => DeductionStrategy::Fifo]);
    $this->location = InventoryLocation::factory()->create();
    $this->sale = Str::uuid7()->toString();

    $this->record = fn (TransactionType $type, array $movements, ?string $key = null): InventoryTransaction => $this->service->recordTransaction([
        'idempotency_key'  => $key ?? fake()->uuid(),
        'reference_type'   => 'sale_sale',
        'reference_id'     => $this->sale,
        'transaction_type' => $type->value,
        'movements'        => array_map(fn (array $movement): array => $movement + [
            'item_id'     => $this->item->id,
            'location_id' => $this->location->id,
            'unit_code'   => $this->unit->code,
        ], $movements),
    ], ['movements.stock']);
    $this->enter = fn (int $quantity, string $cost, ?array $breakdown, array $movement = [], ?string $key = null): InventoryStock => ($this->record)(TransactionType::In, [
        $movement + ['type' => 'in', 'quantity' => $quantity, 'total_cost' => $cost, 'currency_code' => $this->currency->code, 'cost_breakdown' => $breakdown],
    ], $key)->movements->sole()->stock;
    $this->takeOut = fn (int ...$quantities): Collection => ($this->record)(
        TransactionType::Out,
        array_map(fn (int $quantity): array => ['type' => 'out', 'quantity' => $quantity], $quantities),
    )->movements->sortBy('id')->values();
});

it('keeps what the cost of a lot is made of exact through its sales and transfers', function (): void {
    $lot = ($this->enter)(10, '12.03', yoghurtCost(1003, 57, 143, 180));

    expect($lot->only(['unit_cost', 'total_cost', 'on_hand_cost']))->toBe(['unit_cost' => 120, 'total_cost' => 1203, 'on_hand_cost' => 1203])
        ->and($lot->refresh()->cost_breakdown)->toEqual(yoghurtCost(1003, 57, 143, 180));

    $sale = ($this->takeOut)(3)->sole();
    expect($sale->total_cost)->toBe(359)
        ->and($sale->refresh()->cost_breakdown)->toEqual(yoghurtCost(300, 17, 42, 54))
        ->and($lot->refresh()->on_hand_cost)->toBe(844);

    $destination = InventoryLocation::factory()->create();
    $transfer = ($this->record)(TransactionType::Transfer, [['quantity' => 4, 'to_location_id' => $destination->id]]);
    $moved = $transfer->movements->firstWhere('movement_type', MovementType::In)->stock;
    expect($transfer->movements->firstWhere('movement_type', MovementType::Out)->cost_breakdown)->toEqual(yoghurtCost(402, 22, 58, 72))
        ->and($lot->refresh()->on_hand_cost)->toBe(362)
        ->and($moved->only(['unit_cost', 'total_cost', 'on_hand_cost']))->toBe(['unit_cost' => 120, 'total_cost' => 482, 'on_hand_cost' => 482])
        ->and($moved->refresh()->cost_breakdown)->toEqual(yoghurtCost(402, 22, 58, 72));

    $last = ($this->takeOut)(3)->sole();
    expect($last->total_cost)->toBe(362)
        ->and($last->cost_breakdown)->toEqual(yoghurtCost(301, 18, 43, 54))
        ->and($lot->refresh()->on_hand_cost)->toBe(0)
        ->and($lot->total_cost)->toBe(1203)
        ->and($lot->cost_breakdown)->toEqual(yoghurtCost(1003, 57, 143, 180));
});

it('brings goods back with the piece of the cost they left with', function (bool $isFromBlocked): void {
    $lot = ($this->enter)(10, '12.03', yoghurtCost(1003, 57, 143, 180));
    if ($isFromBlocked) {
        ($this->record)(TransactionType::Block, [['quantity' => 3]]);
    }
    $sale = ($this->record)(TransactionType::Out, [['type' => 'out', 'quantity' => 3, 'is_from_blocked' => $isFromBlocked]]);

    $this->service->reverseTransaction($sale->id);
    // the same reversal asked again finds the first one
    $this->service->reverseTransaction($sale->id);

    $returned = InventoryStock::query()->whereKeyNot($lot->id)->sole();
    expect($returned->only(['quantity', 'total_cost', 'on_hand_cost']))->toBe(['quantity' => 3, 'total_cost' => 359, 'on_hand_cost' => 359])
        ->and($returned->cost_breakdown)->toEqual(yoghurtCost(300, 17, 42, 54))
        ->and($lot->refresh()->on_hand_cost)->toBe(844);
})->with(['from the goods available' => false, 'from goods blocked for the sale' => true]);

it('brings a transfer back whole, leaving nothing behind', function (): void {
    ($this->enter)(10, '12.03', yoghurtCost(1003, 57, 143, 180));
    $destination = InventoryLocation::factory()->create();
    $transfer = ($this->record)(TransactionType::Transfer, [['quantity' => 4, 'to_location_id' => $destination->id]]);

    $reversal = $this->service->reverseTransaction($transfer->id, with: ['movements.stock']);

    $moved = InventoryStock::query()->where('location_id', $destination->id)->sole();
    $back = $reversal->movements->firstWhere('movement_type', MovementType::In)->stock;
    expect($moved->only(['remaining', 'on_hand_cost']))->toBe(['remaining' => 0, 'on_hand_cost' => 0])
        ->and($back->total_cost)->toBe($moved->total_cost)
        ->and($back->cost_breakdown)->toEqual($moved->cost_breakdown)
        ->and((int) InventoryStock::query()->sum('on_hand_cost'))->toBe(1203);
});

it('splits the parts of a bundle component by component, their quantity per bundle left alone', function (): void {
    $bundle = fn (array $yoghurt, int $sugar): array => [
        ['item_id' => 'yoghurt', 'quantity' => 2, 'parts' => [
            ['family' => 'base', 'amount' => $yoghurt[0]],
            ['family' => 'charge', 'code' => 'transport', 'amount' => $yoghurt[1]],
            ['family' => 'non_recoverable_tax', 'amount' => $yoghurt[2]],
        ]],
        ['item_id' => 'sugar', 'quantity' => 1, 'parts' => [['family' => 'base', 'amount' => $sugar]]],
    ];
    $lot = ($this->enter)(5, '10.16', $bundle([803, 46, 115], 52));
    expect($lot->unit_cost)->toBe(203);

    $first = ($this->takeOut)(1)->sole();
    $second = ($this->takeOut)(2)->sole();

    expect($first->total_cost)->toBe(202)
        ->and($second->total_cost)->toBe(406)
        ->and($second->cost_breakdown)->toEqual($bundle([321, 18, 46], 21))
        ->and($lot->refresh()->on_hand_cost)->toBe(1016 - 202 - 406);
});

it('takes a cost nothing more is known about as a single part', function (): void {
    $lot = ($this->enter)(10, '10.03', null);
    $exit = ($this->takeOut)(3)->sole();
    ($this->record)(TransactionType::Adjustment, [['quantity' => 9]]);

    $found = InventoryStock::query()->whereKeyNot($lot->id)->sole();
    expect($lot->cost_breakdown)->toEqual([['family' => 'base', 'amount' => 1003]])
        ->and($exit->cost_breakdown)->toEqual([['family' => 'base', 'amount' => 300]])
        // 703 for the 7 left, so 200.86 for 2 more
        ->and($found->total_cost)->toBe(200)
        ->and($found->cost_breakdown)->toEqual([['family' => 'base', 'amount' => 200]]);
});

it('gives an adjustment down its piece as any exit', function (): void {
    $lot = ($this->enter)(10, '12.03', yoghurtCost(1003, 57, 143, 180));

    $adjustment = ($this->record)(TransactionType::Adjustment, [['quantity' => 7]]);

    expect($adjustment->movements->sole()->cost_breakdown)->toEqual(yoghurtCost(300, 17, 42, 54))
        ->and($lot->refresh()->on_hand_cost)->toBe(844);
});

it('counts what an earlier movement of the transaction took from the same lot', function (): void {
    $lot = ($this->enter)(10, '10.03', null);
    ($this->record)(TransactionType::Block, [['quantity' => 2]]);

    $exits = ($this->takeOut)(3, 4);

    expect($exits->pluck('total_cost')->all())->toBe([300, 402])
        ->and($lot->refresh()->on_hand_cost)->toBe(301);

    ($this->record)(TransactionType::Out, [['type' => 'out', 'quantity' => 1, 'is_from_blocked' => true], ['type' => 'out', 'quantity' => 1, 'is_from_blocked' => true]]);

    expect($lot->refresh()->on_hand_cost)->toBe(101)
        ->and((int) $lot->movements()->where('movement_type', MovementType::Out)->sum('total_cost'))->toBe(902);
});

it('leaves out a lot an earlier movement of the transaction emptied', function (): void {
    $older = ($this->enter)(10, '10.03', null);
    $this->travel(1)->minutes();
    $newer = ($this->enter)(10, '20.00', null);

    $exits = ($this->takeOut)(10, 10);

    expect($exits->map(fn (InventoryMovement $movement): array => [$movement->stock_id, $movement->quantity, $movement->total_cost])->all())
        ->toBe([[$older->id, 10, 1003], [$newer->id, 10, 2000]]);
});

it('moves no cost when goods are blocked or released', function (): void {
    $lot = ($this->enter)(10, '12.03', yoghurtCost(1003, 57, 143, 180));

    $block = ($this->record)(TransactionType::Block, [['quantity' => 6]]);
    $release = ($this->record)(TransactionType::Release, [['quantity' => 2]]);

    expect($lot->refresh()->on_hand_cost)->toBe(1203)
        ->and($block->movements->sole()->cost_breakdown)->toBeNull()
        ->and($release->movements->sole()->cost_breakdown)->toBeNull();
});

it('converts the parts of a cost in another currency so that they still make it', function (): void {
    $foreign = Currency::factory()->create(['precision' => 2]);
    DB::table('organization_settings')->where('organization_id', $this->organizationId)->update([
        'enable_currencies' => json_encode([$this->currency->code, $foreign->code], JSON_THROW_ON_ERROR),
    ]);
    ExchangeRate::factory()->create([
        'organization_id'      => $this->organizationId,
        'source_currency_code' => $foreign->code,
        'target_currency_code' => $this->currency->code,
        'rate'                 => '1.333',
        'effective_at'         => now()->subMinute(),
    ]);
    Sentinel::setTeam($this->organizationId);

    $lot = ($this->enter)(10, '12.03', yoghurtCost(1003, 57, 143, 180), ['currency_code' => $foreign->code]);

    // 1603.599, rounded to 1604, is shared by the three costs; the VAT, 239.94, is on its own
    expect($lot->total_cost)->toBe(1604)
        ->and($lot->cost_breakdown)->toEqual(yoghurtCost(1337, 76, 191, 240));
});

it('values quantities at the average cost of what is on hand in a location, rounded once', function (): void {
    ($this->enter)(10, '0.70', null);
    $this->travel(1)->minutes();
    ($this->enter)(5, '0.41', null);
    ($this->takeOut)(3);
    ($this->record)(TransactionType::Block, [['quantity' => 2]]);
    $elsewhere = InventoryLocation::factory()->create();
    $unknown = Str::uuid7()->toString();

    // 90 for the 12 left, blocked ones included: 7.5 each
    expect($this->service->averageCosts($this->location->id, $this->currency->code, [$this->item->id => 3, $unknown => 4]))->toBe([$this->item->id => 22, $unknown => 0])
        ->and($this->service->averageCosts($elsewhere->id, $this->currency->code, [$this->item->id => 3]))->toBe([$this->item->id => 0])
        ->and($this->service->averageCosts($this->location->id, Currency::factory()->create()->code, [$this->item->id => 3]))->toBe([$this->item->id => 0])
        ->and($this->service->averageCosts($this->location->id, $this->currency->code, []))->toBe([]);
});

it('refuses a breakdown that does not add up to the cost of the entry', function (): void {
    try {
        ($this->enter)(10, '12.02', yoghurtCost(1003, 57, 143, 180));
        $this->fail('The entry should have been refused.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toBe([
            'movements.0.cost_breakdown' => ['The parts of the cost breakdown must add up to the total cost: they make 1203 minor units instead of 1202.'],
        ]);
    }

    expect(InventoryStock::query()->count())->toBe(0);
});

it('refuses a breakdown it could not read later', function (array $breakdown): void {
    try {
        ($this->enter)(10, '10.03', $breakdown);
        $this->fail('The entry should have been refused.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toBe(['movements.0.cost_breakdown' => [__('inventory::validation.cost_breakdown_invalid')]]);
    }

    expect(InventoryStock::query()->count())->toBe(0);
})->with([
    'an unknown family'              => [[['family' => 'discount', 'amount' => 1003]]],
    'no family'                      => [[['amount' => 1003]]],
    'a component without a quantity' => [[['item_id' => 'yoghurt', 'parts' => [['family' => 'base', 'amount' => 1003]]]]],
]);

it('refuses a breakdown on anything but an entry', function (TransactionType $type, array $movement): void {
    ($this->enter)(10, '10.03', null);
    $destination = InventoryLocation::factory()->create();
    $movement += $type === TransactionType::Transfer ? ['to_location_id' => $destination->id] : [];

    expect(fn (): InventoryTransaction => ($this->record)($type, [$movement + ['quantity' => 1, 'cost_breakdown' => [['family' => 'base', 'amount' => 100]]]]))
        ->toThrow(ValidationException::class, 'cost_breakdown field is prohibited');
})->with([
    'an exit'       => [TransactionType::Out, ['type' => 'out']],
    'an adjustment' => [TransactionType::Adjustment, []],
    'a transfer'    => [TransactionType::Transfer, []],
    'a block'       => [TransactionType::Block, []],
    'a release'     => [TransactionType::Release, []],
]);

it('does not take the same key for another breakdown', function (): void {
    $key = fake()->uuid();
    $lot = ($this->enter)(10, '12.03', yoghurtCost(1003, 57, 143, 180), key: $key);

    expect(($this->enter)(10, '12.03', yoghurtCost(1003, 57, 143, 180), key: $key)->id)->toBe($lot->id)
        ->and(fn (): InventoryStock => ($this->enter)(10, '12.03', yoghurtCost(1002, 58, 143, 180), key: $key))
        ->toThrow(IdempotencyKeyReuseException::class);
});
