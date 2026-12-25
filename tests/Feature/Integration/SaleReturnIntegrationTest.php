<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Testing\TestResponse;
use Lahatre\Catalog\Models\PriceLevel;
use Lahatre\Catalog\Models\StockLocation;
use Lahatre\Customer\Models\Customer;
use Lahatre\Inventory\Models\InventoryItem;
use Lahatre\Inventory\Models\InventoryLocation;
use Lahatre\Inventory\Models\InventoryMovement;
use Lahatre\Inventory\Models\InventoryStock;
use Lahatre\Inventory\Models\InventoryTransaction;
use Lahatre\Sale\Enums\SaleReturnStatus;
use Lahatre\Sale\Models\Sale;
use Lahatre\Sale\Models\SaleLine;
use Lahatre\Sale\Models\SaleLineSource;
use Lahatre\Sale\Models\SaleReturn;
use Lahatre\Sale\Models\SaleReturnLineOrigin;
use Lahatre\Tax\Tests\Concerns\InteractsWithTaxTenant;

uses(DatabaseTransactions::class, InteractsWithTaxTenant::class);

const SALE_RETURN_PERMISSIONS = [
    'sale_sale.view', 'sale_sale.create', 'sale_sale.update', 'sale_sale.approve', 'sale_sale.confirm', 'sale_sale.cancel',
    'sale_sale.create_fulfillment', 'sale_sale.prepare_fulfillment', 'sale_sale.complete_fulfillment', 'sale_sale.cancel_fulfillment',
    'sale_sale.create_return', 'sale_sale.update_return', 'sale_sale.delete_return', 'sale_sale.complete_return', 'sale_sale.cancel_return',
];

beforeEach(function (): void {
    $this->withoutMiddleware(ThrottleRequests::class);
    $this->setUpTaxTenant();
    $this->authenticateTaxMember(SALE_RETURN_PERMISSIONS);

    $this->retail = PriceLevel::factory()->create(['organization_id' => $this->organization->id, 'name' => 'retail']);
    $this->customer = Customer::factory()->create(['organization_id' => $this->organization->id, 'name' => 'Ada']);
    $this->main = saleWarehouse('Main');
    $this->spare = saleWarehouse('Spare');
    $this->rice = saleStockedVariant('Rice', $this->retail->id);
});

/** @param list<array{0: SaleLine, 1: StockLocation|null, 2: int, 3?: string|null, 4?: InventoryStock|null}> $lines [sale line, warehouse, kg, delivery, lot] */
function returnPayload(array $lines, string $reason = 'Customer changed their mind'): array
{
    return [
        'reason' => $reason,
        'lines'  => array_map(fn (array $line): array => [
            'sale_line_id'      => $line[0]->id,
            'stock_location_id' => $line[1]?->id,
            'quantity'          => $line[2],
            'fulfillment_id'    => $line[3] ?? null,
            'stock_id'          => ($line[4] ?? null)?->id,
        ], $lines),
    ];
}

function draftReturn(Sale $sale, array $lines): TestResponse
{
    return test()->postJson("/v1/sale/sales/{$sale->id}/returns?response=resource&include=lines", returnPayload($lines));
}

function returnGesture(Sale $sale, string $returnId, string $gesture, array $body = []): TestResponse
{
    return test()->postJson("/v1/sale/sales/{$sale->id}/returns/{$returnId}/{$gesture}?response=resource&include=lines.origins", $body);
}

function completedReturn(Sale $sale, array $lines): string
{
    $returnId = (string) draftReturn($sale, $lines)->assertCreated()->json('data.id');
    returnGesture($sale, $returnId, 'complete')->assertOk();

    return $returnId;
}

/**
 * A progress billing sale of 25 kg, delivered from Main in three times, each time from a new lot:
 * 10 kg at 100 per kg, 10 at 120, then 5 at 150.
 *
 * @return array{0: Sale, 1: SaleLine, 2: list<string>, 3: list<InventoryStock>} the sale, its line, its deliveries and their lots
 */
function saleDeliveredThreeTimes(): array
{
    $sale = confirmedSaleWithSources('progress_billing', [[test()->rice, 25]]);
    $line = lineOf($sale, test()->rice);
    $deliveries = $lots = [];
    foreach ([[10, 1000], [10, 1200], [5, 750]] as [$kilograms, $cost]) {
        $lots[] = saleStockLot(test()->rice, test()->main, $kilograms, $cost);
        $deliveries[] = completedFulfillment($sale, [[$line, test()->main, $kilograms]]);
    }

    return [$sale->refresh(), $line->refresh(), $deliveries, $lots];
}

/** @return list<array{0: string, 1: int|null}> the delivery and the cost of each origin, in the order they were taken */
function originsOf(string $returnId): array
{
    return SaleReturnLineOrigin::query()
        ->whereRelation('returnLine', 'return_id', $returnId)
        ->with('fulfillmentLine')
        ->orderBy('id')
        ->get()
        ->map(fn (SaleReturnLineOrigin $origin): array => [(string) $origin->fulfillmentLine?->fulfillment_id, $origin->total_cost])
        ->all();
}

/** What the stock and the counters of the sale look like. */
function returnedSaleState(Sale $sale): array
{
    $sources = SaleLineSource::query()->whereIn('sale_line_id', $sale->lines()->pluck('id'))->orderBy('stock_location_id')->get();

    return [
        'main'      => saleStockInKg(test()->rice, test()->main),
        'spare'     => saleStockInKg(test()->rice, test()->spare),
        'delivered' => $sale->lines()->orderBy('id')->pluck('delivered_quantity')->all(),
        'sources'   => $sources->map->only(['stock_location_id', 'quantity', 'delivered_quantity'])->all(),
        'fully'     => $sale->refresh()->is_fully_delivered,
    ];
}

it('takes goods back from the latest delivery first, each at the cost it left at, and owes them again', function (): void {
    [$sale, $line, $deliveries] = saleDeliveredThreeTimes();
    expect($sale->is_fully_delivered)->toBeTrue();

    $returnId = (string) draftReturn($sale, [[$line, $this->spare, 8]])
        ->assertCreated()
        ->assertJsonPath('data.status', 'draft')
        ->assertJsonPath('data.reason', 'Customer changed their mind')
        ->assertJsonPath('data.lines.0.quantity', 8)
        ->assertJsonPath('data.lines.0.unit_code', 'kg')
        ->assertJsonPath('data.lines.0.total_cost', null)
        ->json('data.id');
    expect(saleStockInKg($this->rice, $this->spare))->toBe(0.0)
        ->and($line->refresh()->delivered_quantity)->toBe($line->quantity);

    returnGesture($sale, $returnId, 'complete')
        ->assertOk()
        ->assertJsonPath('data.status', 'completed')
        ->assertJsonPath('data.lines.0.total_cost', 1110)
        ->assertJsonCount(2, 'data.lines.0.origins');

    $return = SaleReturn::query()->findOrFail($returnId);
    $entered = InventoryStock::query()->where('location_id', $this->spare->inventoryLocation()->firstOrFail()->id)->orderBy('id')->get();
    expect(originsOf($returnId))->toBe([[$deliveries[2], 750], [$deliveries[1], 360]])
        ->and($return->number)->toStartWith('RT-')
        ->and($return->created_by)->not->toBeNull()
        ->and($return->completed_by)->not->toBeNull()
        ->and($return->completed_at)->not->toBeNull()
        ->and($entered->pluck('total_cost')->all())->toBe([750, 360])
        ->and($entered->sum('blocked'))->toBe(0)
        ->and(saleStockInKg($this->rice, $this->spare))->toBe(8.0)
        ->and($line->refresh()->delivered_quantity)->toBe((int) ($line->quantity * 17 / 25))
        ->and($sale->refresh()->is_fully_delivered)->toBeFalse()
        ->and(SaleLineSource::query()->where('sale_line_id', $line->id)->sole()->only(['stock_location_id', 'quantity', 'delivered_quantity']))
        ->toBe(['stock_location_id' => $this->main->id, 'quantity' => $line->delivered_quantity, 'delivered_quantity' => $line->delivered_quantity]);

    $transaction = InventoryTransaction::query()->findOrFail($return->in_transaction_id);
    expect([$transaction->reference_type, $transaction->reference_id, $transaction->metadata])->toBe(['sale_return', $returnId, ['sale_return_id' => $returnId]]);

    completedFulfillment($sale, [[$line, $this->spare, 8]]);
    expect($sale->refresh()->is_fully_delivered)->toBeTrue()
        ->and(saleStockInKg($this->rice, $this->spare))->toBe(0.0);
});

it('takes goods back from the delivery or the lot named', function (): void {
    [$sale, $line, $deliveries, $lots] = saleDeliveredThreeTimes();
    saleStockLot($this->rice, $this->main, 1);

    $byDelivery = completedReturn($sale, [[$line, $this->main, 4, $deliveries[0]]]);
    $byLot = completedReturn($sale, [[$line, $this->main, 2, $deliveries[1], $lots[1]]]);

    expect(originsOf($byDelivery))->toBe([[$deliveries[0], 400]])
        ->and(originsOf($byLot))->toBe([[$deliveries[1], 240]]);
});

it('takes the last lot of a delivery first unless one is named', function (): void {
    $first = saleStockLot($this->rice, $this->main, 3, 300);
    $second = saleStockLot($this->rice, $this->main, 3, 600);
    $sale = confirmedSaleWithSources('progress_billing', [[$this->rice, 6]]);
    $line = lineOf($sale, $this->rice);
    $delivery = completedFulfillment($sale, [[$line, $this->main, 6]]);
    $out = InventoryMovement::query()->where('movement_type', 'out')->whereIn('stock_id', [$first->id, $second->id])->orderBy('id')->get();

    $unnamed = completedReturn($sale, [[$line, $this->main, 1]]);
    $named = completedReturn($sale, [[$line, $this->main, 1, $delivery, InventoryStock::query()->findOrFail($out[0]->stock_id)]]);

    expect($out)->toHaveCount(2)
        ->and(originsOf($unnamed)[0][1])->toBe(intdiv((int) $out[1]->total_cost, 3))
        ->and(originsOf($named)[0][1])->toBe(intdiv((int) $out[0]->total_cost, 3));
});

it('serves a line that names its delivery before one that does not, whatever their order', function (): void {
    [$sale, $line, $deliveries] = saleDeliveredThreeTimes();

    $returnId = completedReturn($sale, [
        [$line, $this->main, 5],
        [$line, $this->spare, 5, $deliveries[2]],
    ]);

    $costs = SaleReturn::query()->findOrFail($returnId)->lines()->get()->mapWithKeys(fn ($line): array => [(string) $line->stock_location_id => $line->total_cost])->all();
    expect($costs)->toEqualCanonicalizing([$this->main->id => 600, $this->spare->id => 750])
        ->and($costs[$this->spare->id])->toBe(750);
});

it('serves a line that names its lot before one that names only the delivery', function (): void {
    $lots = [saleStockLot($this->rice, $this->main, 3, 300), saleStockLot($this->rice, $this->main, 3, 600)];
    $sale = confirmedSaleWithSources('progress_billing', [[$this->rice, 6]]);
    $line = lineOf($sale, $this->rice);
    $delivery = completedFulfillment($sale, [[$line, $this->main, 6]]);
    $last = InventoryMovement::query()->where('movement_type', 'out')->whereIn('stock_id', array_column($lots, 'id'))->orderByDesc('id')->firstOrFail();

    $returnId = completedReturn($sale, [
        [$line, $this->spare, 3, $delivery],
        [$line, $this->main, 3, $delivery, InventoryStock::query()->findOrFail($last->stock_id)],
    ]);

    $costs = SaleReturn::query()->findOrFail($returnId)->lines()->pluck('total_cost', 'stock_location_id');
    expect($costs[$this->main->id])->toBe($last->total_cost)
        ->and($costs[$this->spare->id])->toBe(900 - $last->total_cost);
});

it('gives back exactly what left, whatever the pieces and the cancelled returns between them', function (): void {
    saleStockLot($this->rice, $this->main, 3, 100);
    $sale = confirmedSaleWithSources('progress_billing', [[$this->rice, 3]]);
    $line = lineOf($sale, $this->rice);
    completedFulfillment($sale, [[$line, $this->main, 3]]);

    $first = completedReturn($sale, [[$line, $this->main, 1]]);
    $second = completedReturn($sale, [[$line, $this->main, 1]]);
    returnGesture($sale, $first, 'cancel', ['reason' => 'Wrong sale'])->assertOk();
    $third = completedReturn($sale, [[$line, $this->main, 1]]);
    $fourth = completedReturn($sale, [[$line, $this->main, 1]]);

    expect(collect([$second, $third, $fourth])->sum(fn (string $id): int => (int) originsOf($id)[0][1]))->toBe(100)
        ->and($line->refresh()->delivered_quantity)->toBe(0)
        ->and(SaleLineSource::query()->where('sale_line_id', $line->id)->exists())->toBeFalse();
    draftReturn($sale, [[$line, $this->main, 1]])->assertUnprocessable()->assertJsonPath('code', 'sale.return_exceeds_delivered');
});

it('leaves out what was lost on the way', function (): void {
    saleStockLot($this->rice, $this->main, 7, 1000);
    $sale = confirmedSaleWithSources('progress_billing', [[$this->rice, 7]]);
    $line = lineOf($sale, $this->rice);
    $lostCost = completedWithLosses($sale, [[$line, $this->main, 7]], [[$this->main, 2]])->assertOk()->json('data.lines.0.lost_cost');

    draftReturn($sale, [[$line, $this->main, 6]])->assertUnprocessable()->assertJsonPath('code', 'sale.return_exceeds_delivered');
    $returnId = completedReturn($sale, [[$line, $this->main, 5]]);

    expect($lostCost)->toBeGreaterThan(0)
        ->and(originsOf($returnId)[0][1])->toBe(1000 - $lostCost)
        ->and($line->refresh()->delivered_quantity)->toBe(0);
});

it('brings goods back with the metadata and the current date of their lot, as the item now expires or not', function (bool $expires, ?string $date, ?string $expected): void {
    $lot = saleStockLot($this->rice, $this->main, 5);
    $lot->update(['expiration_date' => '2027-06-30', 'metadata' => ['origin' => 'Save']]);
    $sale = confirmedSaleWithSources('progress_billing', [[$this->rice, 5]]);
    $line = lineOf($sale, $this->rice);
    completedFulfillment($sale, [[$line, $this->main, 5]]);
    $lot->refresh()->update(['expiration_date' => $date]);
    InventoryItem::query()->where('itemable_id', $this->rice->id)->update(['is_expirable' => $expires]);

    completedReturn($sale, [[$line, $this->spare, 5]]);

    $entered = InventoryStock::query()->where('location_id', $this->spare->inventoryLocation()->firstOrFail()->id)->sole();
    expect($entered->expiration_date?->toDateString())->toBe($expected)
        ->and($entered->metadata)->toBe(['origin' => 'Save']);
})->with([
    'the date was corrected since'     => [true, '2027-12-31', '2027-12-31'],
    'the item expires but has no date' => [true, null, null],
    'the item stopped expiring since'  => [false, '2027-06-30', null],
]);

it('only counts the goods when the item started or stopped tracking its stock since they left', function (bool $trackedAtDelivery): void {
    $flour = saleStockedVariant('Flour', $this->retail->id, isTracked: $trackedAtDelivery);
    saleStockLot($flour, $this->main, 5, 500);
    $sale = confirmedSaleWithSources('progress_billing', [[$flour, 5]]);
    $line = lineOf($sale, $flour);
    completedFulfillment($sale, [[$line, $trackedAtDelivery ? $this->main : null, 5]]);
    $before = saleStockInKg($flour, $this->main);
    InventoryItem::query()->where('itemable_id', $flour->id)->update(['stock_tracking_enabled' => !$trackedAtDelivery]);

    $returnId = completedReturn($sale, [[$line, null, 2]]);

    $return = SaleReturn::query()->findOrFail($returnId);
    expect($return->in_transaction_id)->toBeNull()
        ->and(saleStockInKg($flour, $this->main))->toBe($before)
        ->and(originsOf($returnId)[0][1])->toBe($trackedAtDelivery ? 200 : null)
        ->and($line->refresh()->delivered_quantity)->toBe((int) ($line->quantity * 3 / 5));

    returnGesture($sale, $returnId, 'cancel', ['reason' => 'Wrong sale'])->assertOk();
    expect($line->refresh()->delivered_quantity)->toBe($line->quantity);
})->with(['tracked, then not' => [true], 'not tracked, then tracked' => [false]]);

it('takes back an item that tracks no stock without a warehouse, moving no stock', function (): void {
    $water = saleStockedVariant('Water', $this->retail->id, isTracked: false);
    $sale = confirmedSaleWithSources('progress_billing', [[$water, 4]]);
    $line = lineOf($sale, $water);
    completedFulfillment($sale, [[$line, null, 4]]);

    draftReturn($sale, [[$line, $this->main, 1]])->assertUnprocessable()->assertJsonPath('code', 'sale.sources_on_untracked_items');
    $returnId = completedReturn($sale, [[$line, null, 1]]);

    expect(SaleReturn::query()->findOrFail($returnId)->in_transaction_id)->toBeNull()
        ->and($line->refresh()->delivered_quantity)->toBe((int) ($line->quantity * 3 / 4));
    $this->getJson("/v1/sale/sales/{$sale->id}/returns/{$returnId}?include=lines.origins")
        ->assertOk()
        ->assertJsonPath('data.lines.0.total_cost', null)
        ->assertJsonPath('data.lines.0.origins.0.stock_id', null)
        ->assertJsonPath('data.lines.0.origins.0.total_cost', null);
});

it('refuses a draft that takes back what the customer does not have', function (): void {
    [$sale, $line, $deliveries, $lots] = saleDeliveredThreeTimes();

    $refused = [
        'more than was delivered'       => [[$line, $this->main, 26]],
        'more than the delivery gave'   => [[$line, $this->main, 6, $deliveries[2]]],
        'a lot of another delivery'     => [[$line, $this->main, 1, $deliveries[2], $lots[0]]],
        'too much over two lines'       => [[$line, $this->main, 20], [$line, $this->spare, 6]],
        'too much over the named lines' => [[$line, $this->main, 3, $deliveries[2]], [$line, $this->main, 3, $deliveries[2], $lots[2]]],
    ];
    foreach ($refused as $lines) {
        draftReturn($sale, $lines)
            ->assertUnprocessable()
            ->assertJsonPath('code', 'sale.return_exceeds_delivered')
            ->assertJsonCount(1, 'context.items');
    }

    expect(SaleReturn::query()->exists())->toBeFalse();
});

it('refuses a draft whose lines are malformed or name something outside the sale', function (): void {
    [$sale, $line, $deliveries, $lots] = saleDeliveredThreeTimes();
    $other = confirmedSaleWithSources('progress_billing', [[$this->rice, 1]]);
    saleStockLot($this->rice, $this->main, 1);
    $otherDelivery = completedFulfillment($other, [[lineOf($other, $this->rice), $this->main, 1]]);

    draftReturn($sale, [[$line, $this->main, 1], [$line, $this->main, 2]])->assertUnprocessable()->assertJsonValidationErrors(['lines.1.sale_line_id']);
    draftReturn($sale, [[$line, $this->main, 1, null, $lots[0]]])->assertUnprocessable()->assertJsonValidationErrors(['lines.0.fulfillment_id']);
    draftReturn($sale, [[lineOf($other, $this->rice), $this->main, 1]])->assertUnprocessable()->assertJsonValidationErrors(['lines.0.sale_line_id']);
    draftReturn($sale, [[$line, $this->main, 1, $otherDelivery]])->assertUnprocessable()->assertJsonValidationErrors(['lines.0.fulfillment_id']);
    draftReturn($sale, [[$line, null, 1, $deliveries[0]]])->assertUnprocessable()->assertJsonPath('code', 'sale.return_warehouses_missing');
    draftReturn($sale, [[$line, saleWarehouse('Closed', isActive: false), 1]])->assertUnprocessable()->assertJsonPath('code', 'sale.warehouses_unavailable');
    $this->postJson("/v1/sale/sales/{$sale->id}/returns", returnPayload([[$line, $this->main, 1]], reason: ''))->assertUnprocessable()->assertJsonValidationErrors(['reason']);
});

it('checks everything again at completion, moving nothing when refused', function (): void {
    [$sale, $line, $deliveries] = saleDeliveredThreeTimes();
    $tooMuch = (string) draftReturn($sale, [[$line, $this->main, 20]])->assertCreated()->json('data.id');
    $fromCancelled = (string) draftReturn($sale, [[$line, $this->main, 1, $deliveries[2]]])->assertCreated()->json('data.id');
    $toClosed = (string) draftReturn($sale, [[$line, $this->spare, 1]])->assertCreated()->json('data.id');
    completedReturn($sale, [[$line, $this->main, 10, $deliveries[0]]]);
    fulfillmentGesture($sale, $deliveries[2], 'cancel', ['reason' => 'Never left'])->assertOk();
    InventoryLocation::query()->where('external_id', $this->spare->id)->update(['is_active' => false]);
    $before = returnedSaleState($sale);

    returnGesture($sale, $tooMuch, 'complete')->assertUnprocessable()->assertJsonPath('code', 'sale.return_exceeds_delivered');
    returnGesture($sale, $fromCancelled, 'complete')->assertUnprocessable()->assertJsonPath('code', 'sale.return_exceeds_delivered');
    returnGesture($sale, $toClosed, 'complete')->assertUnprocessable()->assertJsonPath('code', 'sale.warehouses_unavailable');

    expect(returnedSaleState($sale))->toBe($before);
});

it('takes returns only on an active progress billing sale', function (): void {
    saleStockLot($this->rice, $this->main, 10);
    $counter = confirmedSaleWithSources('counter', [[$this->rice, 2, [[$this->main, 2]]]]);
    $approved = approvedSaleWithSources('progress_billing', [[$this->rice, 2]]);

    draftReturn($counter, [[lineOf($counter, $this->rice), $this->main, 1]])->assertUnprocessable()->assertJsonPath('code', 'sale.returns_not_taken');
    draftReturn($approved, [[lineOf($approved, $this->rice), $this->main, 1]])->assertUnprocessable()->assertJsonPath('code', 'sale.sale_not_active');
});

it('changes and deletes a draft freely, and nothing else', function (): void {
    [$sale, $line, $deliveries] = saleDeliveredThreeTimes();
    $returnId = (string) draftReturn($sale, [[$line, $this->main, 8]])->assertCreated()->json('data.id');
    $url = "/v1/sale/sales/{$sale->id}/returns/{$returnId}";

    $this->putJson("{$url}?response=resource&include=lines", returnPayload([[$line, $this->spare, 2, $deliveries[0]]], 'Damaged bags'))
        ->assertOk()
        ->assertJsonPath('data.reason', 'Damaged bags')
        ->assertJsonCount(1, 'data.lines')
        ->assertJsonPath('data.lines.0.quantity', 2)
        ->assertJsonPath('data.lines.0.fulfillment_id', $deliveries[0]);
    returnGesture($sale, $returnId, 'cancel', ['reason' => 'Mistake'])->assertUnprocessable()->assertJsonPath('code', 'sale.return_not_in_status');
    $this->deleteJson($url)->assertNoContent();
    expect(SaleReturn::query()->whereKey($returnId)->exists())->toBeFalse();

    $completed = completedReturn($sale, [[$line, $this->main, 1]]);
    $url = "/v1/sale/sales/{$sale->id}/returns/{$completed}";
    $this->putJson($url, returnPayload([[$line, $this->main, 2]]))->assertUnprocessable()->assertJsonPath('code', 'sale.return_not_in_status');
    $this->deleteJson($url)->assertUnprocessable()->assertJsonPath('code', 'sale.return_not_in_status');
    returnGesture($sale, $completed, 'complete')->assertUnprocessable()->assertJsonPath('code', 'sale.return_not_in_status');
    $this->getJson("/v1/sale/sales/{$sale->id}/returns")->assertOk()->assertJsonCount(1, 'data');
});

it('cancels a return recorded by mistake back to how the sale stood, for good', function (): void {
    [$sale, $line] = saleDeliveredThreeTimes();
    $before = returnedSaleState($sale);
    $returnId = completedReturn($sale, [[$line, $this->spare, 8]]);

    returnGesture($sale, $returnId, 'cancel')->assertUnprocessable()->assertJsonValidationErrors(['reason']);
    returnGesture($sale, $returnId, 'cancel', ['reason' => 'Wrong sale'])
        ->assertOk()
        ->assertJsonPath('data.status', 'cancelled')
        ->assertJsonPath('data.cancellation_reason', 'Wrong sale');

    $return = SaleReturn::query()->findOrFail($returnId);
    expect(returnedSaleState($sale))->toBe($before)
        ->and($return->status)->toBe(SaleReturnStatus::Cancelled)
        ->and($return->cancelled_by)->not->toBeNull()
        ->and($return->cancelled_at)->not->toBeNull();

    returnGesture($sale, $returnId, 'cancel', ['reason' => 'Again'])->assertUnprocessable()->assertJsonPath('code', 'sale.return_not_in_status');
    completedReturn($sale, [[$line, $this->spare, 25]]);
});

it('refuses to cancel a return whose goods left the stock since, or whose warehouse closed', function (): void {
    [$sale, $line] = saleDeliveredThreeTimes();
    $returnId = completedReturn($sale, [[$line, $this->spare, 5]]);
    $other = confirmedSaleWithSources('progress_billing', [[$this->rice, 1]]);

    InventoryLocation::query()->where('external_id', $this->spare->id)->update(['is_active' => false]);
    returnGesture($sale, $returnId, 'cancel', ['reason' => 'Mistake'])->assertUnprocessable()->assertJsonPath('code', 'sale.warehouses_unavailable');
    InventoryLocation::query()->where('external_id', $this->spare->id)->update(['is_active' => true]);

    completedFulfillment($other, [[lineOf($other, $this->rice), $this->spare, 1]]);
    $before = returnedSaleState($sale);
    returnGesture($sale, $returnId, 'cancel', ['reason' => 'Mistake'])->assertUnprocessable()->assertJsonPath('code', 'sale.return_goods_used');
    expect(returnedSaleState($sale))->toBe($before);
});

it('refuses to cancel a return whose goods are blocked for another sale', function (): void {
    [$sale, $line] = saleDeliveredThreeTimes();
    $returnId = completedReturn($sale, [[$line, $this->spare, 5]]);
    $other = confirmedSaleWithSources('progress_billing', [[$this->rice, 1]]);
    $fulfillmentId = (string) draftFulfillment($other, [[lineOf($other, $this->rice), $this->spare, 1]])->assertCreated()->json('data.id');

    fulfillmentGesture($other, $fulfillmentId, 'ready')->assertOk();
    returnGesture($sale, $returnId, 'cancel', ['reason' => 'Mistake'])->assertUnprocessable()->assertJsonPath('code', 'sale.return_goods_used');
    fulfillmentGesture($other, $fulfillmentId, 'unready')->assertOk();
    returnGesture($sale, $returnId, 'cancel', ['reason' => 'Mistake'])->assertOk();
});

it('says the goods left when their item stopped tracking stock or was deleted since', function (array $change): void {
    [$sale, $line] = saleDeliveredThreeTimes();
    $returnId = completedReturn($sale, [[$line, $this->spare, 5]]);
    $other = confirmedSaleWithSources('progress_billing', [[$this->rice, 5]]);
    completedFulfillment($other, [[lineOf($other, $this->rice), $this->spare, 5]]);
    InventoryItem::query()->where('itemable_id', $this->rice->id)->update($change);

    returnGesture($sale, $returnId, 'cancel', ['reason' => 'Mistake'])->assertUnprocessable()->assertJsonPath('code', 'sale.return_goods_used');
})->with([
    'no longer tracked' => [['stock_tracking_enabled' => false]],
    'deleted'           => [['deleted_at' => '2026-12-25 00:00:00']],
]);

it('cancels a return whatever became of a warehouse named for goods that entered no stock', function (): void {
    $flour = saleStockedVariant('Flour', $this->retail->id, isTracked: false);
    saleStockLot($this->rice, $this->main, 2);
    $sale = confirmedSaleWithSources('progress_billing', [[$this->rice, 2], [$flour, 2]]);
    completedFulfillment($sale, [[lineOf($sale, $this->rice), $this->main, 2], [lineOf($sale, $flour), null, 2]]);
    InventoryItem::query()->where('itemable_id', $flour->id)->update(['stock_tracking_enabled' => true]);
    $returnId = completedReturn($sale, [[lineOf($sale, $this->rice), $this->main, 1], [lineOf($sale, $flour), $this->spare, 1]]);
    InventoryLocation::query()->where('external_id', $this->spare->id)->update(['is_active' => false]);

    returnGesture($sale, $returnId, 'cancel', ['reason' => 'Mistake'])->assertOk();
    expect($sale->refresh()->is_fully_delivered)->toBeTrue()
        ->and(saleStockInKg($flour, $this->spare))->toBe(0.0);
});

it('refuses to cancel a return whose goods were delivered again, or are about to be', function (): void {
    [$sale, $line] = saleDeliveredThreeTimes();
    $returnId = completedReturn($sale, [[$line, $this->spare, 5]]);
    saleStockLot($this->rice, $this->main, 5);
    $again = (string) draftFulfillment($sale, [[$line, $this->main, 1]])->assertCreated()->json('data.id');

    fulfillmentGesture($sale, $again, 'ready')->assertOk();
    returnGesture($sale, $returnId, 'cancel', ['reason' => 'Mistake'])->assertUnprocessable()->assertJsonPath('code', 'sale.return_delivered_again');
    fulfillmentGesture($sale, $again, 'complete')->assertOk();
    returnGesture($sale, $returnId, 'cancel', ['reason' => 'Mistake'])->assertUnprocessable()->assertJsonPath('code', 'sale.return_delivered_again');

    fulfillmentGesture($sale, $again, 'cancel', ['reason' => 'Never left'])->assertOk();
    returnGesture($sale, $returnId, 'cancel', ['reason' => 'Mistake'])->assertOk();
    expect($sale->refresh()->is_fully_delivered)->toBeTrue();
});

it('refuses to cancel a fulfillment some of whose goods came back, until the return is cancelled', function (): void {
    [$sale, $line, $deliveries] = saleDeliveredThreeTimes();
    $returnId = completedReturn($sale, [[$line, $this->spare, 1]]);

    fulfillmentGesture($sale, $deliveries[2], 'cancel', ['reason' => 'Never left'])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'sale.fulfillment_returned')
        ->assertJsonPath('context.returns', [SaleReturn::query()->findOrFail($returnId)->number]);
    fulfillmentGesture($sale, $deliveries[0], 'cancel', ['reason' => 'Never left'])->assertOk();
    returnGesture($sale, $returnId, 'cancel', ['reason' => 'Mistake'])->assertOk();
    fulfillmentGesture($sale, $deliveries[2], 'cancel', ['reason' => 'Never left'])->assertOk();
});

it('needs the return permission of each gesture', function (): void {
    [$sale, $line] = saleDeliveredThreeTimes();
    $draft = (string) draftReturn($sale, [[$line, $this->main, 1]])->assertCreated()->json('data.id');
    $completed = completedReturn($sale, [[$line, $this->main, 1]]);
    $url = "/v1/sale/sales/{$sale->id}/returns";
    $gestures = [
        'create_return'   => fn (): TestResponse => $this->postJson($url, returnPayload([[$line, $this->main, 1]])),
        'update_return'   => fn (): TestResponse => $this->putJson("{$url}/{$draft}", returnPayload([[$line, $this->main, 1]])),
        'delete_return'   => fn (): TestResponse => $this->deleteJson("{$url}/{$draft}"),
        'complete_return' => fn (): TestResponse => $this->postJson("{$url}/{$draft}/complete"),
        'cancel_return'   => fn (): TestResponse => $this->postJson("{$url}/{$completed}/cancel", ['reason' => 'Mistake']),
    ];

    foreach ($gestures as $permission => $gesture) {
        $this->authenticateTaxMember(array_values(array_diff(SALE_RETURN_PERMISSIONS, ["sale_sale.{$permission}"])));
        app('auth')->forgetGuards();
        $gesture()->assertForbidden();
    }
});

it('never reaches a return through another sale', function (): void {
    [$sale, $line] = saleDeliveredThreeTimes();
    $returnId = (string) draftReturn($sale, [[$line, $this->main, 1]])->assertCreated()->json('data.id');
    $other = confirmedSaleWithSources('progress_billing', [[$this->rice, 1]]);

    $this->getJson("/v1/sale/sales/{$other->id}/returns/{$returnId}")->assertNotFound();
    $this->deleteJson("/v1/sale/sales/{$other->id}/returns/{$returnId}")->assertNotFound();
    returnGesture($other, $returnId, 'complete')->assertNotFound();
});
