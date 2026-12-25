<?php

declare(strict_types=1);

namespace Lahatre\Inventory\Tests\Feature\Inventory;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Lahatre\Inventory\Enums\DeductionStrategy;
use Lahatre\Inventory\Enums\MovementType;
use Lahatre\Inventory\Enums\TransactionType;
use Lahatre\Inventory\Exceptions\AdjustmentBelowBlockedException;
use Lahatre\Inventory\Exceptions\InsufficientStockException;
use Lahatre\Inventory\Exceptions\InventoryLocationException;
use Lahatre\Inventory\Http\Resources\InventoryItemResource;
use Lahatre\Inventory\Models\InventoryItem;
use Lahatre\Inventory\Models\InventoryLocation;
use Lahatre\Inventory\Models\InventoryMovement;
use Lahatre\Inventory\Models\InventoryStock;
use Lahatre\Inventory\Models\InventoryStockBlock;
use Lahatre\Inventory\Models\InventoryTransaction;
use Lahatre\Inventory\Services\InventoryService;
use Lahatre\Inventory\Tests\Concerns\InteractsWithInventoryTestFixtures;
use Lahatre\Master\Models\Currency;
use Lahatre\Master\Models\Unit;
use Lahatre\Master\Models\UnitGroup;
use Lahatre\ResponseSelection\Testing\RendersApiResources;

uses(RefreshDatabase::class, InteractsWithInventoryTestFixtures::class, RendersApiResources::class);

beforeEach(function (): void {
    $this->ensureInventoryTestTables();
    $this->service = app(InventoryService::class);

    $this->currency = Currency::factory()->create();
    currentTestCase()->configureInventoryCurrency($this->currency->code);
    $this->unit = Unit::factory()->create(['ratio' => 1, 'group_id' => UnitGroup::factory()->create()->id]);
    $this->item = InventoryItem::factory()->create(['base_unit_code' => $this->unit->code, 'deduction_strategy' => DeductionStrategy::Fifo]);
    $this->location = InventoryLocation::factory()->create();
    $this->sale = Str::uuid7()->toString();

    $this->lot = fn (int $quantity, int $daysAgo, int $unitCost = 100, ?int $totalCost = null): InventoryStock => InventoryStock::factory()
        ->for($this->item, 'item')->for($this->location, 'location')->create([
            'base_unit_code' => $this->unit->code,
            'currency_code'  => $this->currency->code,
            'quantity'       => $quantity,
            'remaining'      => $quantity,
            'unit_cost'      => $unitCost,
            'total_cost'     => $totalCost ?? $unitCost * $quantity,
            'created_at'     => now()->subDays($daysAgo),
        ]);

    $this->record = fn (TransactionType $type, array $movements, ?string $reference = null): InventoryTransaction => $this->service->recordTransaction([
        'idempotency_key'  => fake()->uuid(),
        'reference_type'   => 'sale_sale',
        'reference_id'     => $reference ?? $this->sale,
        'transaction_type' => $type->value,
        'movements'        => array_map(fn (array $movement): array => $movement + [
            'item_id'     => $this->item->id,
            'location_id' => $this->location->id,
            'unit_code'   => $this->unit->code,
        ], $movements),
    ]);

    $this->stockOf = fn (InventoryStock $lot): array => InventoryStock::query()->whereKey($lot->id)->firstOrFail()->only(['remaining', 'blocked', 'on_hand']);
    $this->blocksOf = fn (?string $reference = null): array => InventoryStockBlock::query()
        ->where('reference_id', $reference ?? $this->sale)->orderBy('created_at')->orderBy('id')
        ->get()->map(fn (InventoryStockBlock $block): array => [$block->stock_id, $block->quantity])->all();
});

it('blocks goods for its reference in the order they would leave, and nothing else takes them', function (): void {
    $older = ($this->lot)(5, 2);
    $newer = ($this->lot)(10, 1);

    $tx = ($this->record)(TransactionType::Block, [['quantity' => 8]]);

    expect(($this->stockOf)($older))->toBe(['remaining' => 0, 'blocked' => 5, 'on_hand' => 5])
        ->and(($this->stockOf)($newer))->toBe(['remaining' => 7, 'blocked' => 3, 'on_hand' => 10])
        ->and(($this->blocksOf)())->toEqualCanonicalizing([[$older->id, 5], [$newer->id, 3]])
        ->and($tx->movements->sortBy('id')->values()->map(fn (InventoryMovement $movement): array => [$movement->movement_type, $movement->stock_id, $movement->quantity, $movement->total_cost])->all())
        ->toBe([[MovementType::Block, $older->id, 5, 500], [MovementType::Block, $newer->id, 3, 300]]);

    expect(fn (): InventoryTransaction => ($this->record)(TransactionType::Out, [['type' => 'out', 'quantity' => 8]], Str::uuid7()->toString()))
        ->toThrow(InsufficientStockException::class);
});

it('adds a second block of the same reference on a lot to the first, and keeps each reference apart', function (): void {
    $lot = ($this->lot)(10, 1);
    $other = Str::uuid7()->toString();

    ($this->record)(TransactionType::Block, [['quantity' => 2]]);
    ($this->record)(TransactionType::Block, [['quantity' => 3]]);
    ($this->record)(TransactionType::Block, [['quantity' => 4]], $other);

    expect(($this->blocksOf)())->toBe([[$lot->id, 5]])
        ->and(($this->blocksOf)($other))->toBe([[$lot->id, 4]])
        ->and(($this->stockOf)($lot))->toBe(['remaining' => 1, 'blocked' => 9, 'on_hand' => 10]);
});

it('refuses to block more than is available, reporting every movement short', function (): void {
    $lot = ($this->lot)(10, 1);

    try {
        ($this->record)(TransactionType::Block, [['quantity' => 12], ['quantity' => 3]]);
        $this->fail('The block should have been refused.');
    } catch (InsufficientStockException $exception) {
        expect($exception->shortages())->toBe([
            ['movement' => 0, 'item_id' => $this->item->id, 'location_id' => $this->location->id, 'requested' => '12', 'available' => '10', 'unit_code' => $this->unit->code, 'blocked' => false],
        ]);
    }

    expect(($this->stockOf)($lot))->toBe(['remaining' => 10, 'blocked' => 0, 'on_hand' => 10])
        ->and(InventoryStockBlock::query()->count())->toBe(0);
});

it('releases only what its own reference has blocked', function (): void {
    $lot = ($this->lot)(10, 1);
    $other = Str::uuid7()->toString();
    ($this->record)(TransactionType::Block, [['quantity' => 6]]);
    ($this->record)(TransactionType::Block, [['quantity' => 3]], $other);

    $tx = ($this->record)(TransactionType::Release, [['quantity' => 4]]);

    expect(($this->stockOf)($lot))->toBe(['remaining' => 5, 'blocked' => 5, 'on_hand' => 10])
        ->and(($this->blocksOf)())->toBe([[$lot->id, 2]])
        ->and(($this->blocksOf)($other))->toBe([[$lot->id, 3]])
        ->and($tx->movements->sortBy('id')->values()->map(fn (InventoryMovement $movement): array => [$movement->movement_type, $movement->quantity])->all())->toBe([[MovementType::Release, 4]]);

    try {
        ($this->record)(TransactionType::Release, [['quantity' => 3]]);
        $this->fail('The release should have been refused.');
    } catch (InsufficientStockException $exception) {
        expect($exception->shortages()[0])->toMatchArray(['requested' => '3', 'available' => '2', 'blocked' => true]);
    }

    ($this->record)(TransactionType::Release, [['quantity' => 2]]);

    expect(($this->blocksOf)())->toBe([])
        ->and(($this->stockOf)($lot))->toBe(['remaining' => 7, 'blocked' => 3, 'on_hand' => 10]);
});

it('takes blocked goods out for their reference only, at their share of the cost of their lots', function (): void {
    $older = ($this->lot)(5, 2, unitCost: 100, totalCost: 503);
    $newer = ($this->lot)(10, 1, unitCost: 200, totalCost: 2009);
    ($this->record)(TransactionType::Block, [['quantity' => 7]]);

    expect(fn (): InventoryTransaction => ($this->record)(TransactionType::Out, [['type' => 'out', 'quantity' => 1, 'is_from_blocked' => true]], Str::uuid7()->toString()))
        ->toThrow(InsufficientStockException::class);

    $tx = ($this->record)(TransactionType::Out, [['type' => 'out', 'quantity' => 6, 'is_from_blocked' => true]]);

    expect($tx->movements->sortBy('id')->values()->map(fn (InventoryMovement $movement): array => [$movement->movement_type, $movement->stock_id, $movement->quantity, $movement->total_cost, $movement->is_from_blocked])->all())
        ->toBe([[MovementType::Out, $older->id, 5, 503, true], [MovementType::Out, $newer->id, 1, 200, true]])
        ->and(($this->stockOf)($older))->toBe(['remaining' => 0, 'blocked' => 0, 'on_hand' => 0])
        ->and($older->refresh()->on_hand_cost)->toBe(0)
        ->and($newer->refresh()->on_hand_cost)->toBe(1809)
        ->and(($this->stockOf)($newer))->toBe(['remaining' => 8, 'blocked' => 1, 'on_hand' => 9])
        ->and(($this->blocksOf)())->toBe([[$newer->id, 1]]);
});

it('leaves blocked what a release or a blocked deduction is told to, whatever the order of the lots', function (TransactionType $type, array $fields): void {
    $older = ($this->lot)(5, 2);
    $newer = ($this->lot)(5, 1);
    ($this->record)(TransactionType::Block, [['quantity' => 10]]);

    ($this->record)($type, [['quantity' => 6, 'leave_blocked' => [$older->id => 3]] + $fields]);
    expect(($this->blocksOf)())->toEqualCanonicalizing([[$older->id, 3], [$newer->id, 1]]);

    try {
        ($this->record)($type, [['quantity' => 2, 'leave_blocked' => [$older->id => 3]] + $fields]);
        $this->fail('The movement should have been refused.');
    } catch (InsufficientStockException $exception) {
        expect($exception->shortages()[0])->toMatchArray(['requested' => '2', 'available' => '1', 'blocked' => true]);
    }

    ($this->record)($type, [['quantity' => 4] + $fields]);
    expect(($this->blocksOf)())->toBe([]);
})->with([
    'a release'           => [TransactionType::Release, []],
    'a blocked deduction' => [TransactionType::Out, ['type' => 'out', 'is_from_blocked' => true]],
]);

it('sees what the movements before took of a block, whether they named its lot or not', function (): void {
    $older = ($this->lot)(9, 2);
    $newer = ($this->lot)(3, 1);
    ($this->record)(TransactionType::Block, [['quantity' => 12]]);

    ($this->record)(TransactionType::Release, [
        ['quantity' => 3],
        ['quantity' => 3, 'strategy' => 'manual', 'stock_ids' => [$older->id]],
        ['quantity' => 6],
    ]);

    expect(($this->blocksOf)())->toBe([])
        ->and(($this->stockOf)($older))->toBe(['remaining' => 9, 'blocked' => 0, 'on_hand' => 9])
        ->and(($this->stockOf)($newer))->toBe(['remaining' => 3, 'blocked' => 0, 'on_hand' => 3]);
});

it('takes leave_blocked on a release or an outgoing transaction only', function (): void {
    $lot = ($this->lot)(5, 1);

    expect(fn (): InventoryTransaction => ($this->record)(TransactionType::Block, [['quantity' => 1, 'leave_blocked' => [$lot->id => 1]]]))
        ->toThrow(ValidationException::class);
});

it('previews a blocked deduction without keeping anything', function (): void {
    $lot = ($this->lot)(10, 1);
    ($this->record)(TransactionType::Block, [['quantity' => 4]]);

    $this->service->previewTransaction([
        'idempotency_key'  => fake()->uuid(),
        'reference_type'   => 'sale_sale',
        'reference_id'     => $this->sale,
        'transaction_type' => TransactionType::Out->value,
        'movements'        => [['item_id' => $this->item->id, 'location_id' => $this->location->id, 'unit_code' => $this->unit->code, 'type' => 'out', 'quantity' => 4, 'is_from_blocked' => true]],
    ]);

    expect(($this->stockOf)($lot))->toBe(['remaining' => 6, 'blocked' => 4, 'on_hand' => 10])
        ->and(($this->blocksOf)())->toBe([[$lot->id, 4]]);
});

it('accepts is_from_blocked on an outgoing transaction only, and stock fields on no block or release', function (): void {
    ($this->lot)(10, 1);

    expect(fn (): InventoryTransaction => ($this->record)(TransactionType::Block, [['quantity' => 1, 'is_from_blocked' => true]]))
        ->toThrow(ValidationException::class)
        ->and(fn (): InventoryTransaction => ($this->record)(TransactionType::Block, [['quantity' => 1, 'type' => 'out']]))
        ->toThrow(ValidationException::class)
        ->and(fn (): InventoryTransaction => ($this->record)(TransactionType::Release, [['quantity' => 1, 'expiration_date' => '2030-01-01']]))
        ->toThrow(ValidationException::class);
});

it('counts the blocked goods in an adjustment, which only changes what is not blocked', function (): void {
    $lot = ($this->lot)(10, 1);
    ($this->record)(TransactionType::Block, [['quantity' => 4]]);

    ($this->record)(TransactionType::Adjustment, [['quantity' => 7]], Str::uuid7()->toString());

    expect(($this->stockOf)($lot))->toBe(['remaining' => 3, 'blocked' => 4, 'on_hand' => 7]);

    ($this->record)(TransactionType::Adjustment, [['quantity' => 9]], Str::uuid7()->toString());

    expect(InventoryStock::query()->where('item_id', $this->item->id)->sum('on_hand'))->toEqual(9)
        ->and(($this->stockOf)($lot))->toBe(['remaining' => 3, 'blocked' => 4, 'on_hand' => 7]);
});

it('prices an adjustment up at the average of the goods on hand, a lot wholly blocked included', function (): void {
    $blocked = ($this->lot)(4, 2, unitCost: 100);
    ($this->lot)(4, 1, unitCost: 300);
    ($this->record)(TransactionType::Block, [['quantity' => 4, 'strategy' => DeductionStrategy::Manual->value, 'stock_ids' => [$blocked->id]]]);

    ($this->record)(TransactionType::Adjustment, [['quantity' => 10]], Str::uuid7()->toString());

    $added = InventoryStock::query()->where('item_id', $this->item->id)->where('quantity', 2)->firstOrFail();
    expect($added->unit_cost)->toBe(200)
        ->and(($this->stockOf)($blocked))->toBe(['remaining' => 0, 'blocked' => 4, 'on_hand' => 4]);
});

it('refuses an adjustment counting fewer goods than are blocked, naming who blocks them', function (): void {
    $lot = ($this->lot)(10, 1);
    $other = Str::uuid7()->toString();
    ($this->record)(TransactionType::Block, [['quantity' => 4]]);
    ($this->record)(TransactionType::Block, [['quantity' => 2]], $other);

    try {
        ($this->record)(TransactionType::Adjustment, [['quantity' => 5]], Str::uuid7()->toString());
        $this->fail('The adjustment should have been refused.');
    } catch (AdjustmentBelowBlockedException $exception) {
        expect($exception->context())->toMatchArray([
            'item_id'     => $this->item->id,
            'location_id' => $this->location->id,
            'counted'     => '5',
            'blocked'     => '6',
            'unit_code'   => $this->unit->code,
        ])->and($exception->context()['blocks'])->toEqualCanonicalizing([
            ['reference_type' => 'sale_sale', 'reference_id' => $this->sale, 'quantity' => '4'],
            ['reference_type' => 'sale_sale', 'reference_id' => $other, 'quantity' => '2'],
        ]);
    }

    expect(($this->stockOf)($lot))->toBe(['remaining' => 4, 'blocked' => 6, 'on_hand' => 10]);
});

it('reverses a block by releasing it, and the release by blocking the same lots again', function (): void {
    $lot = ($this->lot)(10, 1);
    $block = ($this->record)(TransactionType::Block, [['quantity' => 4]]);

    $this->service->reverseTransaction($block->id);

    expect(($this->stockOf)($lot))->toBe(['remaining' => 10, 'blocked' => 0, 'on_hand' => 10])
        ->and(($this->blocksOf)())->toBe([]);

    ($this->record)(TransactionType::Block, [['quantity' => 3]]);
    $release = ($this->record)(TransactionType::Release, [['quantity' => 3]]);
    $this->service->reverseTransaction($release->id);

    expect(($this->stockOf)($lot))->toBe(['remaining' => 7, 'blocked' => 3, 'on_hand' => 10])
        ->and(($this->blocksOf)())->toBe([[$lot->id, 3]]);
});

it('reverses a delivery of blocked goods into a new lot blocked again for the same reference', function (): void {
    $lot = ($this->lot)(10, 1);
    ($this->record)(TransactionType::Block, [['quantity' => 4]]);
    $delivery = ($this->record)(TransactionType::Out, [['type' => 'out', 'quantity' => 4, 'is_from_blocked' => true]]);

    $reversal = $this->service->reverseTransaction($delivery->id);

    $returned = InventoryStock::query()->where('item_id', $this->item->id)->whereKeyNot($lot->id)->firstOrFail();
    expect(($this->stockOf)($returned))->toBe(['remaining' => 0, 'blocked' => 4, 'on_hand' => 4])
        ->and($returned->unit_cost)->toBe(100)
        ->and(($this->blocksOf)())->toBe([[$returned->id, 4]])
        ->and($reversal->movements->sortBy('id')->pluck('movement_type')->all())->toBe([MovementType::In, MovementType::Block]);
});

it('refuses to reverse an entry whose lot has goods blocked', function (): void {
    $entry = $this->service->recordTransaction([
        'idempotency_key'  => fake()->uuid(),
        'reference_type'   => 'purchase_order',
        'reference_id'     => Str::uuid7()->toString(),
        'transaction_type' => TransactionType::In->value,
        'movements'        => [['item_id' => $this->item->id, 'location_id' => $this->location->id, 'unit_code' => $this->unit->code, 'type' => 'in', 'quantity' => 5, 'total_cost' => 5, 'currency_code' => $this->currency->code]],
    ]);
    ($this->record)(TransactionType::Block, [['quantity' => 1]]);

    expect(fn (): InventoryTransaction => $this->service->reverseTransaction($entry->id))->toThrow(InsufficientStockException::class);
});

it('lets a reference settle what it blocked in a location made inactive, and nothing else move there', function (): void {
    $lot = ($this->lot)(10, 1);
    ($this->record)(TransactionType::Block, [['quantity' => 6]]);
    $this->location->update(['is_active' => false]);

    foreach ([
        'block'     => [TransactionType::Block, ['quantity' => 1]],
        'free out'  => [TransactionType::Out, ['type' => 'out', 'quantity' => 1]],
        'entry'     => [TransactionType::In, ['type' => 'in', 'quantity' => 1, 'total_cost' => 100, 'currency_code' => $this->currency->code]],
        'adjusting' => [TransactionType::Adjustment, ['quantity' => 9]],
    ] as $gesture => [$type, $movement]) {
        expect(fn (): InventoryTransaction => ($this->record)($type, [$movement]))
            ->toThrow(ValidationException::class, 'The selected location is invalid or inactive.', $gesture);
    }

    ($this->record)(TransactionType::Release, [['quantity' => 2]]);
    ($this->record)(TransactionType::Out, [['type' => 'out', 'quantity' => 4, 'is_from_blocked' => true]]);

    expect(($this->stockOf)($lot))->toBe(['remaining' => 6, 'blocked' => 0, 'on_hand' => 6])
        ->and(($this->blocksOf)())->toBe([]);
});

it('keeps a location holding only blocked goods from being deleted', function (): void {
    $warehouse = $this->createTestWarehouse();
    $this->location = $this->service->createLocation($warehouse);
    ($this->lot)(3, 1);
    ($this->record)(TransactionType::Block, [['quantity' => 3]]);

    expect(fn () => $this->service->deleteLocation($warehouse))->toThrow(InventoryLocationException::class);
});

it('totals the blocked goods of an item per location, a lot wholly blocked still counted as active', function (): void {
    ($this->lot)(3, 2);
    ($this->lot)(5, 1);
    ($this->record)(TransactionType::Block, [['quantity' => 4]]);

    $rendered = $this->renderApiResource($this->item, InventoryItemResource::class, 'total_remaining,total_blocked,active_lots_count,locations');

    expect($rendered)->toMatchArray([
        'total_remaining'   => 4,
        'total_blocked'     => 4,
        'active_lots_count' => 2,
        'locations'         => [['location_id' => $this->location->id, 'total_remaining' => 4, 'total_blocked' => 4, 'active_lots_count' => 2]],
    ]);
});
