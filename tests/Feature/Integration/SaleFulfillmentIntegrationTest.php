<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Lahatre\Catalog\Models\CatalogItemPrice;
use Lahatre\Catalog\Models\PriceLevel;
use Lahatre\Catalog\Models\StockLocation;
use Lahatre\Customer\Models\Customer;
use Lahatre\Inventory\Enums\MovementType;
use Lahatre\Inventory\Models\InventoryItem;
use Lahatre\Inventory\Models\InventoryLocation;
use Lahatre\Inventory\Models\InventoryMovement;
use Lahatre\Inventory\Models\InventoryStock;
use Lahatre\Inventory\Models\InventoryTransaction;
use Lahatre\Master\Contracts\MasterInterface;
use Lahatre\Sale\Enums\FulfillmentStatus;
use Lahatre\Sale\Enums\SaleStatus;
use Lahatre\Sale\Models\Fulfillment;
use Lahatre\Sale\Models\FulfillmentLine;
use Lahatre\Sale\Models\FulfillmentLineLoss;
use Lahatre\Sale\Models\Sale;
use Lahatre\Sale\Models\SaleLine;
use Lahatre\Sale\Models\SaleLineSource;
use Lahatre\Sale\Models\SaleTransition;
use Lahatre\Tax\Tests\Concerns\InteractsWithTaxTenant;

uses(DatabaseTransactions::class, InteractsWithTaxTenant::class);

const SALE_FULFILLMENT_PERMISSIONS = [
    'sale_sale.create', 'sale_sale.update', 'sale_sale.approve',
    'sale_sale.confirm', 'sale_sale.cancel', 'sale_sale.change_sources',
    'sale_sale.create_fulfillment', 'sale_sale.update_fulfillment', 'sale_sale.delete_fulfillment',
    'sale_sale.prepare_fulfillment', 'sale_sale.complete_fulfillment', 'sale_sale.cancel_fulfillment',
];

beforeEach(function (): void {
    $this->withoutMiddleware(ThrottleRequests::class);
    $this->setUpTaxTenant();
    $this->authenticateTaxMember(SALE_FULFILLMENT_PERMISSIONS);

    $this->retail = PriceLevel::factory()->create(['organization_id' => $this->organization->id, 'name' => 'retail']);
    $this->customer = Customer::factory()->create(['organization_id' => $this->organization->id, 'name' => 'Ada']);
    $this->main = saleWarehouse('Main');
    $this->spare = saleWarehouse('Spare');
    $this->rice = saleStockedVariant('Rice', $this->retail->id);
    saleStockLot($this->rice, $this->main, 10);
    saleStockLot($this->rice, $this->spare, 10);
});

it('hands a counter sale over at confirmation, from its sources, untracked lines whole', function (): void {
    $water = saleStockedVariant('Water', $this->retail->id, isTracked: false);
    $sale = confirmedSaleWithSources('counter', [
        [$this->rice, 7, [[$this->main, 4], [$this->spare, 3]]],
        [$water, 2],
    ]);

    $fulfillment = Fulfillment::query()->where('sale_id', $sale->id)->sole();
    $rice = lineOf($sale, $this->rice);

    expect($fulfillment->status)->toBe(FulfillmentStatus::Completed)
        ->and($fulfillment->number)->toStartWith('FL-')
        ->and(riceAt($this->main))->toBe(['remaining' => 6.0, 'blocked' => 0.0])
        ->and(riceAt($this->spare))->toBe(['remaining' => 7.0, 'blocked' => 0.0])
        ->and($rice->delivered_quantity)->toBe($rice->quantity)
        ->and(lineOf($sale, $water)->delivered_quantity)->toBe(lineOf($sale, $water)->quantity)
        ->and(sourceOf($rice, $this->main)->delivered_quantity)->toBe(sourceOf($rice, $this->main)->quantity)
        ->and($fulfillment->lines()->whereNull('stock_location_id')->count())->toBe(1)
        ->and($fulfillment->lines()->where('stock_location_id', $this->main->id)->value('total_cost'))->toBeGreaterThan(0)
        ->and($sale->refresh()->is_fully_delivered)->toBeTrue();

    $this->getJson("/v1/sale/sales/{$sale->id}?include=lines")
        ->assertJsonPath('data.lines.0.delivered_quantity', 7)
        ->assertJsonPath('data.lines.0.left_to_deliver', 0);
});

it('refuses to confirm a counter sale the stock no longer covers, moving nothing', function (): void {
    $sale = approvedSaleWithSources('counter', [[$this->rice, 4, [[$this->main, 4]]]]);
    InventoryStock::query()->update(['remaining' => 0, 'quantity' => 0]);

    $this->postJson("/v1/sale/sales/{$sale->id}/confirm")
        ->assertUnprocessable()
        ->assertJsonPath('code', 'sale.confirmation_blocked')
        ->assertJsonPath('context.blocked_by', 'sale.stock_short');

    expect($sale->refresh()->status->value)->toBe('approved')
        ->and(Fulfillment::query()->where('sale_id', $sale->id)->exists())->toBeFalse();
});

it('takes no fulfillment on a counter sale', function (): void {
    $sale = confirmedSaleWithSources('counter', [[$this->rice, 4, [[$this->main, 4]]]]);

    draftFulfillment($sale, [[lineOf($sale, $this->rice), $this->main, 1]])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'sale.fulfillments_not_taken');
});

it('blocks a bill and hold sale at confirmation and hands it over from the blocked goods', function (): void {
    $sale = confirmedSaleWithSources('bill_and_hold', [[$this->rice, 7, [[$this->main, 4], [$this->spare, 3]]]]);
    $line = lineOf($sale, $this->rice);

    expect(riceAt($this->main))->toBe(['remaining' => 6.0, 'blocked' => 4.0])
        ->and(riceAt($this->spare))->toBe(['remaining' => 7.0, 'blocked' => 3.0]);

    $fulfillmentId = (string) draftFulfillment($sale, [[$line, $this->main, 3]])->assertCreated()->assertJsonPath('data.status', 'draft')->json('data.id');
    fulfillmentGesture($sale, $fulfillmentId, 'ready')->assertOk()->assertJsonPath('data.status', 'ready');
    expect(riceAt($this->main))->toBe(['remaining' => 6.0, 'blocked' => 4.0]);

    fulfillmentGesture($sale, $fulfillmentId, 'complete')->assertOk()->assertJsonPath('data.status', 'completed');

    expect(riceAt($this->main))->toBe(['remaining' => 6.0, 'blocked' => 1.0])
        ->and(sourceOf($line, $this->main)->delivered_quantity)->toBe(sourceOf($line, $this->main)->quantity - (int) (sourceOf($line, $this->main)->quantity / 4))
        ->and($line->refresh()->delivered_quantity)->toBe((int) ($line->quantity * 3 / 7));

    fulfillmentGesture($sale, $fulfillmentId, 'complete')
        ->assertUnprocessable()
        ->assertJsonPath('code', 'sale.fulfillment_not_in_status');
    expect(riceAt($this->main))->toBe(['remaining' => 6.0, 'blocked' => 1.0]);
});

it('lets inventory refuse a warehouse closed before the goods leave, on the line that named it', function (): void {
    $counter = approvedSaleWithSources('counter', [[$this->rice, 2, [[$this->main, 2]]]]);
    $held = confirmedSaleWithSources('bill_and_hold', [[$this->rice, 2, [[$this->spare, 2]]]]);
    InventoryLocation::query()->whereIn('external_id', [$this->main->id, $this->spare->id])->update(['is_active' => false]);

    $this->postJson("/v1/sale/sales/{$counter->id}/confirm")
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['lines.0.sources.0.stock_location_id']);
    draftFulfillment($held, [[lineOf($held, $this->rice), $this->spare, 1]])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'sale.warehouses_unavailable');

    expect(riceAt($this->main))->toBe(['remaining' => 10.0, 'blocked' => 0.0])
        ->and(riceAt($this->spare))->toBe(['remaining' => 8.0, 'blocked' => 2.0]);
});

it('settles what a sale holds in a warehouse closed since: a ready fulfillment hands it over, new sources move the rest', function (): void {
    $sale = confirmedSaleWithSources('bill_and_hold', [[$this->rice, 5, [[$this->spare, 5]]]]);
    $line = lineOf($sale, $this->rice);
    $fulfillmentId = (string) draftFulfillment($sale, [[$line, $this->spare, 2]])->assertCreated()->json('data.id');
    fulfillmentGesture($sale, $fulfillmentId, 'ready')->assertOk();
    InventoryLocation::query()->where('external_id', $this->spare->id)->update(['is_active' => false]);

    fulfillmentGesture($sale, $fulfillmentId, 'complete')->assertOk()->assertJsonPath('data.status', 'completed');
    changeHeldSources($sale, $line, [[$this->spare, 3], [$this->main, 2]])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['lines.0.sources.0.stock_location_id']);
    changeHeldSources($sale, $line, [[$this->spare, 2], [$this->main, 3]])->assertNoContent();

    expect(riceAt($this->spare))->toBe(['remaining' => 8.0, 'blocked' => 0.0])
        ->and(riceAt($this->main))->toBe(['remaining' => 7.0, 'blocked' => 3.0]);
});

it('keeps a bill and hold fulfillment within its line sources', function (): void {
    $sale = confirmedSaleWithSources('bill_and_hold', [[$this->rice, 7, [[$this->main, 4], [$this->spare, 3]]]]);
    $line = lineOf($sale, $this->rice);
    $elsewhere = saleWarehouse('Elsewhere');

    draftFulfillment($sale, [[$line, $elsewhere, 1]])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'sale.fulfillment_outside_sources');
    draftFulfillment($sale, [[$line, $this->spare, 4]])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'sale.fulfillment_exceeds_left');

    $first = (string) draftFulfillment($sale, [[$line, $this->spare, 2]])->assertCreated()->json('data.id');
    $second = (string) draftFulfillment($sale, [[$line, $this->spare, 2]])->assertCreated()->json('data.id');
    fulfillmentGesture($sale, $first, 'ready')->assertOk();
    draftFulfillment($sale, [[$line, $this->spare, 2]])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'sale.fulfillment_exceeds_left');
    fulfillmentGesture($sale, $second, 'ready')
        ->assertUnprocessable()
        ->assertJsonPath('code', 'sale.fulfillment_exceeds_left');
});

it('asks for a warehouse for a tracked item and none for an untracked one', function (): void {
    $water = saleStockedVariant('Water', $this->retail->id, isTracked: false);
    $sale = confirmedSaleWithSources('progress_billing', [[$this->rice, 4], [$water, 2]]);

    draftFulfillment($sale, [[lineOf($sale, $this->rice), null, 1]])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'sale.fulfillment_warehouses_missing');
    draftFulfillment($sale, [[lineOf($sale, $water), $this->main, 1]])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'sale.sources_on_untracked_items');

    $fulfillmentId = (string) draftFulfillment($sale, [[lineOf($sale, $water), null, 2]])->assertCreated()->json('data.id');
    fulfillmentGesture($sale, $fulfillmentId, 'ready')->assertOk();
    fulfillmentGesture($sale, $fulfillmentId, 'complete')->assertOk();

    expect(lineOf($sale, $water)->delivered_quantity)->toBe(lineOf($sale, $water)->quantity)
        ->and(SaleLineSource::query()->where('sale_line_id', lineOf($sale, $water)->id)->exists())->toBeFalse();
});

it('goes on without stock for a line sold before its item tracked any', function (string $mode): void {
    $water = saleStockedVariant('Water', $this->retail->id, isTracked: false);
    $sale = approvedSaleWithSources($mode, [[$water, 10], [$this->rice, 1, $mode === 'bill_and_hold' ? [[$this->main, 1]] : null]]);
    $line = lineOf($sale, $water);
    expect($line->is_stock_tracked)->toBeNull();
    $this->postJson("/v1/sale/sales/{$sale->id}/confirm")->assertNoContent();
    $this->getJson("/v1/sale/sales/{$sale->id}?include=lines")
        ->assertOk()
        ->assertJsonPath('data.lines.0.is_stock_tracked', false)
        ->assertJsonPath('data.lines.1.is_stock_tracked', true);
    completedFulfillment($sale, [[$line, null, 7]]);

    InventoryItem::query()->where('itemable_id', $water->id)->update(['stock_tracking_enabled' => true]);
    saleStockLot($water, $this->main, 20);

    draftFulfillment($sale, [[$line, $this->main, 3]])->assertUnprocessable()->assertJsonPath('code', 'sale.sources_on_untracked_items');
    changeHeldSources($sale, $line, [[$this->main, 10]])
        ->assertUnprocessable()
        ->assertJsonPath('code', $mode === 'bill_and_hold' ? 'sale.sources_on_untracked_items' : 'sale.sources_decided_by_fulfillments');
    completedFulfillment($sale, [[$line, null, 3], [lineOf($sale, $this->rice), $this->main, 1]]);
    expect($sale->refresh()->is_fully_delivered)->toBeTrue()
        ->and(saleStockInKg($water, $this->main))->toBe(20.0);

    $next = confirmedSaleWithSources('progress_billing', [[$water, 1]]);
    draftFulfillment($next, [[lineOf($next, $water), null, 1]])->assertUnprocessable()->assertJsonPath('code', 'sale.fulfillment_warehouses_missing');
})->with(['bill_and_hold', 'progress_billing']);

it('refuses to confirm a sale whose item started or stopped tracking its stock since the approval, until its sources change', function (string $mode, bool $trackedAtApproval, string $code): void {
    $flour = saleStockedVariant('Flour', $this->retail->id, isTracked: $trackedAtApproval);
    $lot = saleStockLot($flour, $this->main, 5);
    $sale = approvedSaleWithSources($mode, [[$flour, 5, $trackedAtApproval ? [[$this->main, 5]] : null]]);
    InventoryItem::query()->where('itemable_id', $flour->id)->update(['stock_tracking_enabled' => !$trackedAtApproval]);

    $this->postJson("/v1/sale/sales/{$sale->id}/confirm")->assertUnprocessable()->assertJsonPath('code', 'sale.confirmation_blocked')->assertJsonPath('context.blocked_by', $code);
    expect($sale->refresh()->status)->toBe(SaleStatus::Approved)
        ->and(lineOf($sale, $flour)->is_stock_tracked)->toBeNull();

    changeHeldSources($sale, lineOf($sale, $flour), $trackedAtApproval ? [] : [[$this->main, 5]])->assertNoContent();
    $this->postJson("/v1/sale/sales/{$sale->id}/confirm")->assertNoContent();
    expect(lineOf($sale, $flour)->is_stock_tracked)->toBe(!$trackedAtApproval)
        ->and($sale->refresh()->is_fully_delivered)->toBe($mode === 'counter')
        ->and($lot->refresh()->remaining)->toBe($trackedAtApproval ? $lot->quantity : 0);
})->with(['counter', 'bill_and_hold'])->with([
    'stopped' => [true, 'sale.sources_on_untracked_items'],
    'started' => [false, 'sale.sources_incomplete'],
]);

it('confirms a progress billing sale as its items are that day, since no source is set before', function (bool $trackedAtApproval): void {
    $flour = saleStockedVariant('Flour', $this->retail->id, isTracked: $trackedAtApproval);
    $sale = approvedSaleWithSources('progress_billing', [[$flour, 5]]);
    InventoryItem::query()->where('itemable_id', $flour->id)->update(['stock_tracking_enabled' => !$trackedAtApproval]);

    $this->postJson("/v1/sale/sales/{$sale->id}/confirm")->assertNoContent();
    expect(lineOf($sale, $flour)->is_stock_tracked)->toBe(!$trackedAtApproval);
})->with(['stopped' => [true], 'started' => [false]]);

it('changes where the undelivered goods of an active bill and hold sale are held, keeping what was delivered', function (): void {
    $sale = confirmedSaleWithSources('bill_and_hold', [[$this->rice, 7, [[$this->main, 4], [$this->spare, 3]]]]);
    $line = lineOf($sale, $this->rice);
    $fulfillmentId = (string) draftFulfillment($sale, [[$line, $this->main, 2]])->json('data.id');
    fulfillmentGesture($sale, $fulfillmentId, 'ready')->assertOk();
    fulfillmentGesture($sale, $fulfillmentId, 'complete')->assertOk();

    changeHeldSources($sale, $line, [[$this->main, 1], [$this->spare, 6]])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'sale.committed_sources_dropped');
    changeHeldSources($sale, $line, [[$this->spare, 7]])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'sale.committed_sources_dropped');

    changeHeldSources($sale, $line, [[$this->main, 2], [$this->spare, 5]])->assertNoContent();

    expect(riceAt($this->main))->toBe(['remaining' => 8.0, 'blocked' => 0.0])
        ->and(riceAt($this->spare))->toBe(['remaining' => 5.0, 'blocked' => 5.0])
        ->and(sourceOf($line, $this->main)->delivered_quantity)->toBe(sourceOf($line, $this->main)->quantity)
        ->and(sourceOf($line, $this->spare)->delivered_quantity)->toBe(0)
        ->and($sale->refresh()->status->value)->toBe('active');
});

it('moves only the free part while a fulfillment is ready, leaving what it holds blocked', function (): void {
    $sale = confirmedSaleWithSources('bill_and_hold', [[$this->rice, 7, [[$this->main, 4], [$this->spare, 3]]]]);
    $line = lineOf($sale, $this->rice);
    $fulfillmentId = (string) draftFulfillment($sale, [[$line, $this->main, 3]])->json('data.id');
    fulfillmentGesture($sale, $fulfillmentId, 'ready')->assertOk();

    changeHeldSources($sale, $line, [[$this->main, 2], [$this->spare, 5]])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'sale.committed_sources_dropped');

    changeHeldSources($sale, $line, [[$this->main, 3], [$this->spare, 4]])->assertNoContent();
    expect(riceAt($this->main))->toBe(['remaining' => 7.0, 'blocked' => 3.0])
        ->and(riceAt($this->spare))->toBe(['remaining' => 6.0, 'blocked' => 4.0]);

    fulfillmentGesture($sale, $fulfillmentId, 'complete')->assertOk();
    expect(riceAt($this->main))->toBe(['remaining' => 7.0, 'blocked' => 0.0])
        ->and(sourceOf($line, $this->main)->delivered_quantity)->toBe(sourceOf($line, $this->main)->quantity);
});

it('refuses new held sources the stock does not cover, changing nothing', function (): void {
    $sale = confirmedSaleWithSources('bill_and_hold', [[$this->rice, 12, [[$this->main, 6], [$this->spare, 6]]]]);
    $line = lineOf($sale, $this->rice);

    $this->putJson("/v1/sale/sales/{$sale->id}/sources", [
        'lines' => [['sale_line_id' => $line->id, 'sources' => [['stock_location_id' => $this->main->id, 'quantity' => 12]]]],
    ])->assertUnprocessable()->assertJsonPath('code', 'sale.stock_short');

    expect(riceAt($this->main))->toBe(['remaining' => 4.0, 'blocked' => 6.0])
        ->and(riceAt($this->spare))->toBe(['remaining' => 4.0, 'blocked' => 6.0]);
});

it('hands a progress billing sale over fulfillment by fulfillment, recording where the goods left from', function (): void {
    $sale = confirmedSaleWithSources('progress_billing', [[$this->rice, 9]]);
    $line = lineOf($sale, $this->rice);
    expect(riceAt($this->main))->toBe(['remaining' => 10.0, 'blocked' => 0.0]);

    $first = (string) draftFulfillment($sale, [[$line, $this->main, 3], [$line, $this->spare, 1]])->assertCreated()->json('data.id');
    fulfillmentGesture($sale, $first, 'ready')->assertOk();
    expect(riceAt($this->main))->toBe(['remaining' => 7.0, 'blocked' => 3.0]);

    fulfillmentGesture($sale, $first, 'unready')->assertOk()->assertJsonPath('data.status', 'draft');
    expect(riceAt($this->main))->toBe(['remaining' => 10.0, 'blocked' => 0.0]);

    fulfillmentGesture($sale, $first, 'ready')->assertOk();
    fulfillmentGesture($sale, $first, 'complete')->assertOk();
    expect(riceAt($this->main))->toBe(['remaining' => 7.0, 'blocked' => 0.0])
        ->and(riceAt($this->spare))->toBe(['remaining' => 9.0, 'blocked' => 0.0]);

    $second = (string) draftFulfillment($sale, [[$line, $this->main, 2]])->json('data.id');
    fulfillmentGesture($sale, $second, 'ready')->assertOk();
    fulfillmentGesture($sale, $second, 'complete')->assertOk();

    $this->getJson("/v1/sale/sales/{$sale->id}?include=lines.sources")
        ->assertJsonPath('data.lines.0.delivered_quantity', 6)
        ->assertJsonPath('data.lines.0.left_to_deliver', 3)
        ->assertJsonPath('data.lines.0.sources.0.stock_location_id', $this->main->id)
        ->assertJsonPath('data.lines.0.sources.0.quantity', 5)
        ->assertJsonPath('data.lines.0.sources.0.delivered_quantity', 5)
        ->assertJsonPath('data.lines.0.sources.1.quantity', 1);

    draftFulfillment($sale, [[$line, $this->main, 4]])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'sale.fulfillment_exceeds_left');
});

it('refuses to make a progress billing fulfillment ready when the stock is short, moving nothing', function (): void {
    $sale = confirmedSaleWithSources('progress_billing', [[$this->rice, 15]]);
    $fulfillmentId = (string) draftFulfillment($sale, [[lineOf($sale, $this->rice), $this->main, 12]])->json('data.id');

    fulfillmentGesture($sale, $fulfillmentId, 'ready')
        ->assertUnprocessable()
        ->assertJsonPath('code', 'sale.stock_short')
        ->assertJsonPath('context.shortages.0.stock_location_id', $this->main->id);

    expect(riceAt($this->main))->toBe(['remaining' => 10.0, 'blocked' => 0.0])
        ->and(Fulfillment::query()->findOrFail($fulfillmentId)->status)->toBe(FulfillmentStatus::Draft);
});

it('replaces and deletes only a draft fulfillment', function (): void {
    $sale = confirmedSaleWithSources('progress_billing', [[$this->rice, 9]]);
    $line = lineOf($sale, $this->rice);
    $fulfillmentId = (string) draftFulfillment($sale, [[$line, $this->main, 3]])->json('data.id');

    $this->putJson("/v1/sale/sales/{$sale->id}/fulfillments/{$fulfillmentId}?response=resource&include=lines", [
        'lines' => [['sale_line_id' => $line->id, 'stock_location_id' => $this->spare->id, 'quantity' => 2]],
    ])->assertOk()->assertJsonPath('data.lines.0.stock_location_id', $this->spare->id)->assertJsonPath('data.lines.0.quantity', 2);

    fulfillmentGesture($sale, $fulfillmentId, 'ready')->assertOk();
    $this->deleteJson("/v1/sale/sales/{$sale->id}/fulfillments/{$fulfillmentId}")
        ->assertUnprocessable()
        ->assertJsonPath('code', 'sale.fulfillment_not_in_status');

    fulfillmentGesture($sale, $fulfillmentId, 'unready')->assertOk();
    $this->deleteJson("/v1/sale/sales/{$sale->id}/fulfillments/{$fulfillmentId}")->assertNoContent();
    $this->getJson("/v1/sale/sales/{$sale->id}/fulfillments")->assertOk()->assertJsonCount(0, 'data');
});

it('refuses a fulfillment on a sale that is not confirmed', function (): void {
    $sale = approvedSaleWithSources('progress_billing', [[$this->rice, 9]]);

    draftFulfillment($sale, [[lineOf($sale, $this->rice), $this->main, 1]])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'sale.sale_not_active');
});

it('refuses to cancel a sale once its goods moved in the stock', function (string $mode): void {
    $sale = confirmedSaleWithSources($mode, [[$this->rice, 4, $mode === 'progress_billing' ? null : [[$this->main, 4]]]]);

    $this->postJson("/v1/sale/sales/{$sale->id}/cancel")
        ->assertUnprocessable()
        ->assertJsonPath('code', 'sale.stock_moved');
})->with(['counter', 'bill_and_hold']);

it('cancels a progress billing sale until a fulfillment is ready', function (): void {
    $sale = confirmedSaleWithSources('progress_billing', [[$this->rice, 4]]);
    $fulfillmentId = (string) draftFulfillment($sale, [[lineOf($sale, $this->rice), $this->main, 1]])->json('data.id');
    fulfillmentGesture($sale, $fulfillmentId, 'ready')->assertOk();

    $this->postJson("/v1/sale/sales/{$sale->id}/cancel")->assertUnprocessable()->assertJsonPath('code', 'sale.stock_moved');

    fulfillmentGesture($sale, $fulfillmentId, 'unready')->assertOk();
    $this->postJson("/v1/sale/sales/{$sale->id}/cancel")->assertNoContent();
});

it('cancels a bill and hold fulfillment recorded by mistake: its goods are held for the sale again', function (): void {
    $sale = confirmedSaleWithSources('bill_and_hold', [[$this->rice, 7, [[$this->main, 4], [$this->spare, 3]]]]);
    $line = lineOf($sale, $this->rice);
    $fulfillmentId = completedFulfillment($sale, [[$line, $this->main, 4], [$line, $this->spare, 3]]);
    expect($sale->refresh()->is_fully_delivered)->toBeTrue();

    fulfillmentGesture($sale, $fulfillmentId, 'cancel')->assertUnprocessable()->assertJsonValidationErrors(['reason']);
    fulfillmentGesture($sale, $fulfillmentId, 'cancel', ['reason' => 'Handed over to the wrong customer'])
        ->assertOk()
        ->assertJsonPath('data.status', 'cancelled')
        ->assertJsonPath('data.cancellation_reason', 'Handed over to the wrong customer')
        ->assertJsonPath('data.cancelled_by', SaleTransition::query()->where('sale_id', $sale->id)->where('event', 'confirm')->value('created_by'));

    expect(riceAt($this->main))->toBe(['remaining' => 6.0, 'blocked' => 4.0])
        ->and(riceAt($this->spare))->toBe(['remaining' => 7.0, 'blocked' => 3.0])
        ->and($line->refresh()->delivered_quantity)->toBe(0)
        ->and(sourceOf($line, $this->main)->delivered_quantity)->toBe(0)
        ->and(sourceOf($line, $this->main)->quantity)->toBeGreaterThan(0)
        ->and($sale->refresh()->is_fully_delivered)->toBeFalse()
        ->and(InventoryTransaction::query()->where('reversal_of_transaction_id', Fulfillment::query()->findOrFail($fulfillmentId)->out_transaction_id)->value('metadata'))
        ->toBe(['sale_fulfillment_id' => $fulfillmentId]);

    completedFulfillment($sale, [[$line, $this->main, 1]]);
    $closed = completedFulfillment($sale, [[$line, $this->main, 1], [$line, $this->spare, 1]]);
    InventoryLocation::query()->where('external_id', $this->spare->id)->update(['is_active' => false]);
    fulfillmentGesture($sale, $closed, 'cancel', ['reason' => 'Mistake'])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'sale.warehouses_unavailable')
        ->assertJsonPath('context.stock_location_ids', [$this->spare->id]);
    InventoryLocation::query()->where('external_id', $this->spare->id)->update(['is_active' => true]);
    fulfillmentGesture($sale, $closed, 'cancel', ['reason' => 'Mistake'])->assertOk();
    fulfillmentGesture($sale, (string) Fulfillment::query()->where('sale_id', $sale->id)->where('status', 'completed')->value('id'), 'cancel', ['reason' => 'Mistake'])->assertOk();

    fulfillmentGesture($sale, $fulfillmentId, 'cancel', ['reason' => 'Again'])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'sale.fulfillment_not_in_status');

    completedFulfillment($sale, [[$line, $this->main, 4], [$line, $this->spare, 3]]);
    expect(riceAt($this->main))->toBe(['remaining' => 6.0, 'blocked' => 0.0])
        ->and($sale->refresh()->is_fully_delivered)->toBeTrue();
});

it('cancels a progress billing fulfillment: its goods are free again and the sources it wrote go', function (): void {
    $sale = confirmedSaleWithSources('progress_billing', [[$this->rice, 9]]);
    $line = lineOf($sale, $this->rice);
    completedFulfillment($sale, [[$line, $this->main, 2]]);
    $fulfillmentId = completedFulfillment($sale, [[$line, $this->main, 1], [$line, $this->spare, 3]]);

    fulfillmentGesture($sale, $fulfillmentId, 'cancel', ['reason' => 'Never left the warehouse'])->assertOk();

    expect(riceAt($this->main))->toBe(['remaining' => 8.0, 'blocked' => 0.0])
        ->and(riceAt($this->spare))->toBe(['remaining' => 10.0, 'blocked' => 0.0])
        ->and(sourceOf($line, $this->spare))->toBeNull()
        ->and(sourceOf($line, $this->main)->delivered_quantity)->toBe($line->refresh()->delivered_quantity)
        ->and(sourceOf($line, $this->main)->quantity)->toBe($line->delivered_quantity);
    $this->getJson("/v1/sale/sales/{$sale->id}?include=lines")
        ->assertJsonPath('data.lines.0.delivered_quantity', 2)
        ->assertJsonPath('data.lines.0.left_to_deliver', 7);
});

it('cancels only a completed fulfillment, and none on a counter sale', function (): void {
    $sale = confirmedSaleWithSources('progress_billing', [[$this->rice, 4]]);
    $fulfillmentId = (string) draftFulfillment($sale, [[lineOf($sale, $this->rice), $this->main, 1]])->json('data.id');
    fulfillmentGesture($sale, $fulfillmentId, 'cancel', ['reason' => 'Mistake'])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'sale.fulfillment_not_in_status');

    $counter = confirmedSaleWithSources('counter', [[$this->rice, 2, [[$this->main, 2]]]]);
    $handedOver = (string) Fulfillment::query()->where('sale_id', $counter->id)->value('id');
    fulfillmentGesture($counter, $handedOver, 'cancel', ['reason' => 'Mistake'])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'sale.fulfillments_not_taken');
    expect(riceAt($this->main))->toBe(['remaining' => 8.0, 'blocked' => 0.0]);
});

it('hands a bill and hold fulfillment over with goods lost on the way, holding them again for the sale', function (): void {
    $sale = confirmedSaleWithSources('bill_and_hold', [[$this->rice, 7, [[$this->main, 4], [$this->spare, 3]]]]);
    $line = lineOf($sale, $this->rice);

    $response = completedWithLosses($sale, [[$line, $this->main, 4], [$line, $this->spare, 3]], [[$this->main, 1], [$this->spare, 2]])
        ->assertOk()
        ->assertJsonPath('data.status', 'completed')
        ->assertJsonPath('data.loss_reason', 'Broken on the way')
        ->assertJsonPath('data.lines.0.lost_quantity', 1)
        ->assertJsonPath('data.lines.0.held_again_quantity', 1)
        ->assertJsonPath('data.lines.1.lost_quantity', 2)
        ->assertJsonPath('data.lines.1.held_again_quantity', 2);
    expect($response->json('data.lines.0.lost_cost'))->toBe(intdiv($response->json('data.lines.0.total_cost'), 4));

    expect(riceAt($this->main))->toBe(['remaining' => 5.0, 'blocked' => 1.0])
        ->and(riceAt($this->spare))->toBe(['remaining' => 5.0, 'blocked' => 2.0])
        ->and($sale->refresh()->is_fully_delivered)->toBeFalse();
    $this->getJson("/v1/sale/sales/{$sale->id}?include=lines.sources")
        ->assertJsonPath('data.lines.0.left_to_deliver', 3)
        ->assertJsonPath('data.lines.0.sources.0.quantity', 4)
        ->assertJsonPath('data.lines.0.sources.0.delivered_quantity', 3);

    completedFulfillment($sale, [[$line, $this->main, 1], [$line, $this->spare, 2]]);
    expect(riceAt($this->main))->toBe(['remaining' => 5.0, 'blocked' => 0.0])
        ->and($sale->refresh()->is_fully_delivered)->toBeTrue();
});

it('takes out of the sources what a lost bill and hold line cannot hold again, and holds nothing in a closed warehouse', function (): void {
    $sale = confirmedSaleWithSources('bill_and_hold', [[$this->rice, 10, [[$this->main, 10]]]]);
    $line = lineOf($sale, $this->rice);
    $fulfillmentId = (string) draftFulfillment($sale, [[$line, $this->main, 6]])->json('data.id');
    fulfillmentGesture($sale, $fulfillmentId, 'ready')->assertOk();
    fulfillmentGesture($sale, $fulfillmentId, 'complete', [
        'loss_reason' => 'Stolen',
        'losses'      => [['fulfillment_line_id' => FulfillmentLine::query()->where('fulfillment_id', $fulfillmentId)->value('id'), 'quantity' => 5]],
    ])->assertOk()->assertJsonPath('data.status', 'completed');

    expect(riceAt($this->main))->toBe(['remaining' => 0.0, 'blocked' => 4.0])
        ->and(sourceOf($line, $this->main)->only(['quantity', 'delivered_quantity']))->toBe([
            'quantity'           => (int) ($line->quantity / 2),
            'delivered_quantity' => (int) ($line->quantity / 10),
        ]);

    changeHeldSources($sale, $line, [[$this->main, 5], [$this->spare, 5]])->assertNoContent();
    $spareId = (string) draftFulfillment($sale, [[$line, $this->spare, 5]])->json('data.id');
    fulfillmentGesture($sale, $spareId, 'ready')->assertOk();
    InventoryLocation::query()->where('external_id', $this->spare->id)->update(['is_active' => false]);
    fulfillmentGesture($sale, $spareId, 'complete', [
        'loss_reason' => 'Stolen',
        'losses'      => [['fulfillment_line_id' => FulfillmentLine::query()->where('fulfillment_id', $spareId)->value('id'), 'quantity' => 5]],
    ])->assertOk()->assertJsonPath('data.status', 'completed');
    expect(FulfillmentLine::query()->where('fulfillment_id', $spareId)->value('held_again_quantity'))->toBe(0);

    expect(riceAt($this->spare))->toBe(['remaining' => 5.0, 'blocked' => 0.0])
        ->and(sourceOf($line, $this->spare))->toBeNull();
});

it('hands a progress billing fulfillment over with goods lost on the way, moving nothing more', function (): void {
    $sale = confirmedSaleWithSources('progress_billing', [[$this->rice, 4]]);
    $line = lineOf($sale, $this->rice);

    completedWithLosses($sale, [[$line, $this->main, 4]], [[$this->main, 5]])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'sale.loss_exceeds_lines');
    $fulfillmentId = (string) Fulfillment::query()->where('sale_id', $sale->id)->value('id');
    fulfillmentGesture($sale, $fulfillmentId, 'complete', ['losses' => [['fulfillment_line_id' => FulfillmentLine::query()->where('fulfillment_id', $fulfillmentId)->value('id'), 'quantity' => 1]]])
        ->assertJsonValidationErrors(['loss_reason']);
    fulfillmentGesture($sale, $fulfillmentId, 'complete', ['loss_reason' => 'Fell off', 'losses' => [['fulfillment_line_id' => FulfillmentLine::query()->where('fulfillment_id', $fulfillmentId)->value('id'), 'quantity' => 4]]])
        ->assertOk()
        ->assertJsonPath('data.status', 'completed');

    expect(riceAt($this->main))->toBe(['remaining' => 6.0, 'blocked' => 0.0])
        ->and(sourceOf($line, $this->main)->only(['quantity', 'delivered_quantity']))->toBe(['quantity' => $line->quantity, 'delivered_quantity' => 0])
        ->and($line->refresh()->delivered_quantity)->toBe(0);
});

it('takes the goods lost from the lot named, or else from the last units out, at the real cost of their lots', function (array $losses, array $lostLots): void {
    $beans = saleStockedVariant('Beans', $this->retail->id);
    $lots = [
        'old' => saleStockLot($beans, $this->main, 5, totalCost: 500),
        'new' => saleStockLot($beans, $this->main, 5, totalCost: 1001),
    ];
    $sale = confirmedSaleWithSources('progress_billing', [[$beans, 8]]);
    $line = lineOf($sale, $beans);

    // 8 kg leave: 5 at 500 from the old lot, 3 at 600 from the new one
    $response = completedWithLosses($sale, [[$line, $this->main, 8]], array_map(
        fn (array $loss): array => [$this->main, $loss[0], isset($loss[1]) ? $lots[$loss[1]] : null],
        $losses,
    ))->assertOk()->assertJsonPath('data.lines.0.total_cost', 1100);

    $kept = FulfillmentLineLoss::query()->where('fulfillment_line_id', $response->json('data.lines.0.id'))->get();
    expect($kept)->toHaveCount(count($lostLots))
        ->and($response->json('data.lines.0.lost_cost'))->toBe(array_sum(array_column($lostLots, 1)));
    foreach ($lostLots as $lot => [$quantity, $cost]) {
        $movement = InventoryMovement::query()->where('movement_type', MovementType::Out)->where('stock_id', $lots[$lot]->id)->sole();
        expect($kept->where('out_movement_id', $movement->id)->sole()->only(['quantity', 'total_cost']))->toBe([
            'quantity'   => (int) ($line->quantity / 8 * $quantity),
            'total_cost' => $cost,
        ]);
    }
})->with([
    'no lot named'          => [[[4]], ['new' => [3, 600], 'old' => [1, 100]]],
    'a lot named, not all'  => [[[2, 'old'], [1]], ['old' => [2, 200], 'new' => [1, 200]]],
    'the whole lot, and on' => [[[3, 'new'], [1]], ['new' => [3, 600], 'old' => [1, 100]]],
]);

it('refuses a loss naming a lot the line did not take, or more than it took of it, and hands nothing over', function (): void {
    $beans = saleStockedVariant('Beans', $this->retail->id);
    $old = saleStockLot($beans, $this->main, 5);
    $new = saleStockLot($beans, $this->main, 5);
    $untouched = saleStockLot($beans, $this->main, 5);
    $sale = confirmedSaleWithSources('progress_billing', [[$beans, 8]]);
    $line = lineOf($sale, $beans);

    $response = completedWithLosses($sale, [[$line, $this->main, 8]], [[$this->main, 1, $untouched]])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'sale.loss_outside_lots');
    expect($response->json('message'))->toContain($line->item_sku);

    $fulfillmentLine = FulfillmentLine::query()->where('sale_line_id', $line->id)->sole();
    $loss = fn (InventoryStock $lot, int $quantity): array => ['fulfillment_line_id' => $fulfillmentLine->id, 'stock_id' => $lot->id, 'quantity' => $quantity];
    fulfillmentGesture($sale, $fulfillmentLine->fulfillment_id, 'complete', ['loss_reason' => 'Broken', 'losses' => [$loss($new, 4)]])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'sale.loss_outside_lots');
    fulfillmentGesture($sale, $fulfillmentLine->fulfillment_id, 'complete', ['loss_reason' => 'Broken', 'losses' => [$loss($new, 1), $loss($new, 2)]])
        ->assertJsonValidationErrors(['losses.1.stock_id']);

    expect(saleStockInKg($beans, $this->main, 'blocked'))->toBe(8.0)
        ->and($line->refresh()->delivered_quantity)->toBe(0)
        ->and(FulfillmentLineLoss::query()->count())->toBe(0);

    fulfillmentGesture($sale, $fulfillmentLine->fulfillment_id, 'complete', ['loss_reason' => 'Broken', 'losses' => [$loss($new, 3), $loss($old, 5)]])->assertOk();
    expect($line->refresh()->delivered_quantity)->toBe(0)
        ->and($fulfillmentLine->refresh()->lost_cost)->toBe($fulfillmentLine->total_cost);
});

it('cancels a fulfillment with losses back to how the sale stood, sources changed since or not', function (): void {
    $sale = confirmedSaleWithSources('bill_and_hold', [[$this->rice, 10, [[$this->main, 10]]]]);
    $line = lineOf($sale, $this->rice);
    $fulfillmentId = (string) completedWithLosses($sale, [[$line, $this->main, 10]], [[$this->main, 5]])->json('data.id');
    saleStockLot($this->rice, $this->main, 2);

    expect(riceAt($this->main))->toBe(['remaining' => 2.0, 'blocked' => 0.0]);
    changeHeldSources($sale, $line, [[$this->main, 5], [$this->spare, 5]])->assertNoContent();

    fulfillmentGesture($sale, $fulfillmentId, 'cancel', ['reason' => 'The truck never left'])->assertOk();

    expect(riceAt($this->main))->toBe(['remaining' => 7.0, 'blocked' => 5.0])
        ->and(riceAt($this->spare))->toBe(['remaining' => 5.0, 'blocked' => 5.0])
        ->and(sourceOf($line, $this->main)->only(['quantity', 'delivered_quantity']))->toBe(['quantity' => (int) ($line->quantity / 2), 'delivered_quantity' => 0])
        ->and($line->refresh()->delivered_quantity)->toBe(0);

    $held = confirmedSaleWithSources('bill_and_hold', [[$this->rice, 4, [[$this->spare, 4]]]]);
    $heldLine = lineOf($held, $this->rice);
    $heldId = (string) completedWithLosses($held, [[$heldLine, $this->spare, 4]], [[$this->spare, 3]])->json('data.id');
    expect(riceAt($this->spare))->toBe(['remaining' => 0.0, 'blocked' => 6.0]);

    fulfillmentGesture($held, $heldId, 'cancel', ['reason' => 'The truck never left'])->assertOk();

    expect(riceAt($this->spare))->toBe(['remaining' => 1.0, 'blocked' => 9.0])
        ->and(sourceOf($heldLine, $this->spare)->only(['quantity', 'delivered_quantity']))->toBe(['quantity' => $heldLine->quantity, 'delivered_quantity' => 0]);
});

it('keeps covering what the sale holds when goods come back to another lot than the one chosen', function (): void {
    $beans = saleStockedVariant('Beans', $this->retail->id);
    $chosen = saleStockLot($beans, $this->main, 5);
    saleStockLot($beans, $this->spare, 5);
    $sale = confirmedSaleWithSources('bill_and_hold', [[$beans, 5, [[$this->main, 5, $chosen]]], [$this->rice, 4, [[$this->main, 4]]]]);
    $line = lineOf($sale, $beans);

    $fulfillmentId = completedFulfillment($sale, [[$line, $this->main, 5]]);
    fulfillmentGesture($sale, $fulfillmentId, 'cancel', ['reason' => 'Never left'])->assertOk();
    $back = InventoryStock::query()->where('item_id', $chosen->item_id)->where('blocked', '>', 0)->sole();
    expect(sourceOf($line, $this->main)->stock_ids)->toBe([$chosen->id, $back->id]);

    changeHeldSources($sale, lineOf($sale, $this->rice), [[$this->spare, 4]])->assertNoContent();
    expect(saleStockInKg($beans, $this->main, 'blocked'))->toBe(5.0);

    changeHeldSources($sale, $line, [[$this->spare, 5]])->assertNoContent();
    expect(saleStockInKg($beans, $this->main))->toBe(5.0)
        ->and(saleStockInKg($beans, $this->spare, 'blocked'))->toBe(5.0);
});

it('keeps covering what the sale holds again after a loss, in another lot than the one chosen', function (): void {
    $chosen = InventoryStock::query()->where('location_id', $this->main->inventoryLocation()->firstOrFail()->id)->sole();
    $sale = confirmedSaleWithSources('bill_and_hold', [[$this->rice, 10, [[$this->main, 10, $chosen]]]]);
    $line = lineOf($sale, $this->rice);
    $other = saleStockLot($this->rice, $this->main, 10);

    completedWithLosses($sale, [[$line, $this->main, 10]], [[$this->main, 10]])->assertOk();
    expect(sourceOf($line, $this->main)->stock_ids)->toBe([$chosen->id, $other->id]);

    changeHeldSources($sale, $line, [[$this->spare, 10]])->assertNoContent();
    expect(riceAt($this->main))->toBe(['remaining' => 10.0, 'blocked' => 0.0])
        ->and(riceAt($this->spare))->toBe(['remaining' => 0.0, 'blocked' => 10.0]);
});

/**
 * A bill and hold sale of 10 kg from a new warehouse holding two lots of 5, the older one named by a ready fulfillment.
 *
 * @return array{0: Sale, 1: SaleLine, 2: StockLocation, 3: InventoryStock, 4: InventoryStock, 5: string} the sale, its line, the warehouse, the older lot, the newer one, the fulfillment
 */
function heldSaleWithNamedLot(int $kilograms = 5): array
{
    $depot = saleWarehouse('Depot');
    $older = saleStockLot(test()->rice, $depot, 5);
    $older->forceFill(['created_at' => now()->subMonth()])->save();
    $newer = saleStockLot(test()->rice, $depot, 5);
    $sale = confirmedSaleWithSources('bill_and_hold', [[test()->rice, 10, [[$depot, 10]]]]);
    $line = lineOf($sale, test()->rice);
    $fulfillmentId = (string) draftFulfillment($sale, [[$line, $depot, $kilograms, [$older]]])->assertCreated()->json('data.id');
    fulfillmentGesture($sale, $fulfillmentId, 'ready')->assertOk();

    return [$sale, $line, $depot, $older, $newer, $fulfillmentId];
}

it('leaves the lot a ready fulfillment names to it when another one leaves first', function (): void {
    [$sale, $line, $depot, $older, $newer, $naming] = heldSaleWithNamedLot(kilograms: 3);

    completedFulfillment($sale, [[$line, $depot, 7]]);
    expect($newer->refresh()->on_hand)->toBe(0)
        ->and($older->refresh()->blocked)->toBe((int) ($older->quantity * 3 / 5));

    fulfillmentGesture($sale, $naming, 'complete')->assertOk();
    expect($older->refresh()->on_hand)->toBe(0)
        ->and($sale->refresh()->is_fully_delivered)->toBeTrue();
});

it('refuses to make a fulfillment ready on a lot another ready one names, until it is a draft again', function (): void {
    [$sale, $line, $depot, $older, $newer, $naming] = heldSaleWithNamedLot();
    $second = (string) draftFulfillment($sale, [[$line, $depot, 1, [$older]]])->assertCreated()->json('data.id');

    fulfillmentGesture($sale, $second, 'ready')
        ->assertUnprocessable()
        ->assertJsonPath('code', 'sale.stock_short')
        ->assertJsonPath('context.shortages.0.available', '0');
    expect(Fulfillment::query()->findOrFail($second)->status)->toBe(FulfillmentStatus::Draft);

    fulfillmentGesture($sale, $naming, 'unready')->assertOk();
    fulfillmentGesture($sale, $second, 'ready')->assertOk();
});

it('refuses to make a fulfillment ready on a lot the sale does not hold', function (): void {
    [$sale, $line, $depot] = heldSaleWithNamedLot();
    $free = saleStockLot($this->rice, $depot, 5);
    $fulfillmentId = (string) draftFulfillment($sale, [[$line, $depot, 5, [$free]]])->assertCreated()->json('data.id');

    fulfillmentGesture($sale, $fulfillmentId, 'ready')->assertUnprocessable()->assertJsonPath('code', 'sale.stock_short');
});

it('lets each ready fulfillment leave with its lots when they name some in common, in any order', function (bool $firstLeavesFirst): void {
    [$sale, $line, $depot, $older, $newer, $first] = heldSaleWithNamedLot();
    $second = (string) draftFulfillment($sale, [[$line, $depot, 5, [$older, $newer]]])->assertCreated()->json('data.id');
    fulfillmentGesture($sale, $second, 'ready')->assertOk();

    foreach ($firstLeavesFirst ? [$first, $second] : [$second, $first] as $fulfillmentId) {
        fulfillmentGesture($sale, $fulfillmentId, 'complete')->assertOk();
    }

    $lotsOf = fn (string $id): array => InventoryMovement::query()->where('transaction_id', Fulfillment::query()->findOrFail($id)->out_transaction_id)->pluck('stock_id')->all();
    expect($lotsOf($first))->toBe([$older->id])
        ->and($lotsOf($second))->toBe([$newer->id]);
})->with(['the first ready leaves first' => [true], 'the second leaves first' => [false]]);

it('serves the line that names its lot first when a fulfillment takes the same item in two units', function (): void {
    CatalogItemPrice::factory()->create([
        'organization_id' => $this->organization->id,
        'catalog_item_id' => $this->rice->id,
        'price_level_id'  => $this->retail->id,
        'unit_id'         => app(MasterInterface::class)->unit('g')->id,
        'amount'          => 1,
    ]);
    $depot = saleWarehouse('Depot');
    $older = saleStockLot($this->rice, $depot, 5);
    $older->forceFill(['created_at' => now()->subMonth()])->save();
    saleStockLot($this->rice, $depot, 5);
    $sale = confirmedSaleWithSources('bill_and_hold', [[$this->rice, 5, [[$depot, 5]]], [$this->rice, 5000, [[$depot, 5000]], 'g']]);
    [$inKilograms, $inGrams] = $sale->lines()->orderBy('position')->get()->all();

    $fulfillmentId = completedFulfillment($sale, [[$inKilograms, $depot, 5], [$inGrams, $depot, 5000, [$older]]]);

    $inGramsId = FulfillmentLine::query()->where('fulfillment_id', $fulfillmentId)->where('sale_line_id', $inGrams->id)->sole()->id;
    expect($sale->refresh()->is_fully_delivered)->toBeTrue()
        ->and(InventoryMovement::query()->where('metadata->sale_fulfillment_line_id', $inGramsId)->where('movement_type', 'out')->sole()->stock_id)->toBe($older->id);
});

it('leaves the lot a ready fulfillment names to it when another one is cancelled', function (): void {
    [$sale, $line, $depot, $older, $newer, $naming] = heldSaleWithNamedLot();
    completedWithLosses($sale, [[$line, $depot, 5]], [[$depot, 2]])->assertOk();
    $lossy = (string) Fulfillment::query()->where('sale_id', $sale->id)->where('status', 'completed')->sole()->id;
    changeHeldSources($sale, $line, [[$depot, 8], [$this->main, 2]])->assertNoContent();

    fulfillmentGesture($sale, $lossy, 'cancel', ['reason' => 'Never left'])->assertOk();

    expect($older->refresh()->blocked)->toBe($older->quantity)
        ->and(saleStockInKg($this->rice, $depot, 'blocked'))->toBe(8.0);
    fulfillmentGesture($sale, $naming, 'complete')->assertOk();
});

it('leaves the lot a ready fulfillment names to it when the sources change', function (): void {
    [$sale, $line, $depot, $older, $newer, $naming] = heldSaleWithNamedLot();

    changeHeldSources($sale, $line, [[$depot, 5], [$this->main, 5]])->assertNoContent();

    expect($older->refresh()->blocked)->toBe($older->quantity)
        ->and($newer->refresh()->blocked)->toBe(0);
    fulfillmentGesture($sale, $naming, 'complete')->assertOk();
});

it('writes again the source a loss had emptied when the fulfillment is cancelled, so the goods can leave', function (): void {
    $sale = confirmedSaleWithSources('bill_and_hold', [[$this->rice, 10, [[$this->main, 10]]]]);
    $line = lineOf($sale, $this->rice);
    $fulfillmentId = (string) completedWithLosses($sale, [[$line, $this->main, 10]], [[$this->main, 10]])->json('data.id');
    expect(sourceOf($line, $this->main))->toBeNull();

    fulfillmentGesture($sale, $fulfillmentId, 'cancel', ['reason' => 'The truck never left'])->assertOk();
    expect(sourceOf($line, $this->main)->only(['quantity', 'delivered_quantity']))->toBe(['quantity' => $line->quantity, 'delivered_quantity' => 0])
        ->and(riceAt($this->main))->toBe(['remaining' => 0.0, 'blocked' => 10.0]);

    completedFulfillment($sale, [[$line, $this->main, 10]]);
    expect(riceAt($this->main))->toBe(['remaining' => 0.0, 'blocked' => 0.0])
        ->and($sale->refresh()->is_fully_delivered)->toBeTrue();
});

it('needs the fulfillment permission of each gesture', function (): void {
    $sale = confirmedSaleWithSources('progress_billing', [[$this->rice, 4]]);
    $fulfillmentId = (string) draftFulfillment($sale, [[lineOf($sale, $this->rice), $this->main, 1]])->json('data.id');
    fulfillmentGesture($sale, $fulfillmentId, 'ready')->assertOk();

    $this->authenticateTaxMember(array_values(array_diff(SALE_FULFILLMENT_PERMISSIONS, ['sale_sale.complete_fulfillment'])));
    app('auth')->forgetGuards();

    fulfillmentGesture($sale, $fulfillmentId, 'complete')->assertForbidden();
    fulfillmentGesture($sale, $fulfillmentId, 'unready')->assertOk();

    $this->authenticateTaxMember(SALE_FULFILLMENT_PERMISSIONS);
    app('auth')->forgetGuards();
    $completedId = completedFulfillment($sale, [[lineOf($sale, $this->rice), $this->main, 1]]);
    $this->authenticateTaxMember(array_values(array_diff(SALE_FULFILLMENT_PERMISSIONS, ['sale_sale.cancel_fulfillment'])));
    app('auth')->forgetGuards();

    fulfillmentGesture($sale, $completedId, 'cancel', ['reason' => 'Mistake'])->assertForbidden();
});

it('never reaches a fulfillment through another sale', function (): void {
    $sale = confirmedSaleWithSources('progress_billing', [[$this->rice, 4]]);
    $other = confirmedSaleWithSources('progress_billing', [[$this->rice, 4]]);
    $fulfillmentId = (string) draftFulfillment($sale, [[lineOf($sale, $this->rice), $this->main, 1]])->json('data.id');

    $this->getJson("/v1/sale/sales/{$other->id}/fulfillments/{$fulfillmentId}")->assertNotFound();
    draftFulfillment($other, [[lineOf($sale, $this->rice), $this->main, 1]])
        ->assertJsonValidationErrors(['lines.0.sale_line_id']);
});

it('marks a sale fully delivered once its last fulfillment completes, and filters on it', function (): void {
    $sale = confirmedSaleWithSources('progress_billing', [[$this->rice, 5]]);
    $line = lineOf($sale, $this->rice);
    $deliver = function (int $kilograms) use ($sale, $line): void {
        $fulfillmentId = (string) draftFulfillment($sale, [[$line, $this->main, $kilograms]])->json('data.id');
        fulfillmentGesture($sale, $fulfillmentId, 'ready')->assertOk();
        fulfillmentGesture($sale, $fulfillmentId, 'complete')->assertOk();
    };

    $deliver(3);
    $this->getJson("/v1/sale/sales/{$sale->id}")->assertJsonPath('data.is_fully_delivered', false);

    $deliver(2);
    $this->getJson("/v1/sale/sales/{$sale->id}")->assertJsonPath('data.is_fully_delivered', true);

    $pending = confirmedSaleWithSources('progress_billing', [[$this->rice, 1]]);
    expect($this->getJson('/v1/sale/sales?is_fully_delivered=1')->json('data.*.id'))->toBe([$sale->id])
        ->and($this->getJson('/v1/sale/sales?is_fully_delivered=0')->json('data.*.id'))->toContain($pending->id)->not->toContain($sale->id);
});

it('records who prepared and handed over a fulfillment, and names the gesture behind each stock transaction', function (): void {
    $sale = confirmedSaleWithSources('bill_and_hold', [[$this->rice, 4, [[$this->main, 4]]]]);
    $confirmation = SaleTransition::query()->where('sale_id', $sale->id)->where('event', 'confirm')->sole();
    $fulfillmentId = (string) draftFulfillment($sale, [[lineOf($sale, $this->rice), $this->main, 2]])->json('data.id');
    fulfillmentGesture($sale, $fulfillmentId, 'ready')->assertOk();
    fulfillmentGesture($sale, $fulfillmentId, 'complete')->assertOk();
    $fulfillment = Fulfillment::query()->findOrFail($fulfillmentId);

    expect($confirmation->created_by)->not->toBeNull()
        ->and($fulfillment->created_by)->toBe($confirmation->created_by)
        ->and($fulfillment->ready_by)->toBe($confirmation->created_by)
        ->and($fulfillment->completed_by)->toBe($confirmation->created_by)
        ->and(InventoryTransaction::query()->where('reference_id', $sale->id)->where('transaction_type', 'block')->sole()->metadata)
        ->toBe(['sale_transition_id' => $confirmation->id])
        ->and(InventoryTransaction::query()->whereKey($fulfillment->out_transaction_id)->sole()->metadata)
        ->toBe(['sale_fulfillment_id' => $fulfillment->id]);

    $other = (string) draftFulfillment($sale, [[lineOf($sale, $this->rice), $this->main, 1]])->json('data.id');
    fulfillmentGesture($sale, $other, 'ready')->assertOk();
    fulfillmentGesture($sale, $other, 'unready')->assertOk();
    expect(Fulfillment::query()->findOrFail($other)->ready_by)->toBeNull();
});
