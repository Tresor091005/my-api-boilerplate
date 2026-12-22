<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Testing\TestResponse;
use Lahatre\Catalog\Models\PriceLevel;
use Lahatre\Customer\Models\Customer;
use Lahatre\Inventory\Models\InventoryLocation;
use Lahatre\Inventory\Models\InventoryStock;
use Lahatre\Sale\Models\Sale;
use Lahatre\Sale\Models\SaleLineSource;
use Lahatre\Sale\Models\SaleTransition;
use Lahatre\Tax\Tests\Concerns\InteractsWithTaxTenant;

uses(DatabaseTransactions::class, InteractsWithTaxTenant::class);

const SALE_SOURCES_PERMISSIONS = [
    'sale_sale.view', 'sale_sale.create', 'sale_sale.update',
    'sale_sale.approve', 'sale_sale.confirm', 'sale_sale.change_sources',
];

beforeEach(function (): void {
    $this->withoutMiddleware(ThrottleRequests::class);
    $this->setUpTaxTenant();
    $this->authenticateTaxMember(SALE_SOURCES_PERMISSIONS);

    $this->retail = PriceLevel::factory()->create(['organization_id' => $this->organization->id, 'name' => 'retail']);
    $this->customer = Customer::factory()->create(['organization_id' => $this->organization->id, 'name' => 'Ada']);
    $this->main = saleWarehouse('Main');
    $this->spare = saleWarehouse('Spare');
    $this->rice = saleStockedVariant('Rice', $this->retail->id);
    saleStockLot($this->rice, $this->main, 5);
    saleStockLot($this->rice, $this->spare, 5);
});

/**
 * A draft in the mode; each line is [variant, kg, sources, preferred sources].
 *
 * @param  list<array{0: mixed, 1: int, 2?: list<array<string, mixed>>|null, 3?: list<array<string, mixed>>}>  $lines
 */
function sourcedDraft(string $mode, array $lines): TestResponse
{
    return test()->postJson('/v1/sale/sales?response=resource&include=lines.sources,lines.preferred_sources', [
        'customer_id' => test()->customer->id,
        'mode'        => $mode,
        'lines'       => pricedSaleLines(array_map(fn (array $line): array => array_filter([
            'catalog_item_id'   => $line[0]->id,
            'unit_code'         => 'kg',
            'quantity'          => $line[1],
            'sources'           => $line[2] ?? null,
            'preferred_sources' => $line[3] ?? null,
        ], fn (mixed $value): bool => $value !== null), $lines), test()->retail->id),
    ]);
}

/** @return array{stock_location_id: string, quantity: int} */
function sourceAt(mixed $warehouse, int $kilograms, ?array $stockIds = null): array
{
    return array_filter(['stock_location_id' => $warehouse->id, 'quantity' => $kilograms, 'stock_ids' => $stockIds], fn (mixed $value): bool => $value !== null);
}

function validatedSourcedSale(string $mode, array $lines): string
{
    $saleId = (string) sourcedDraft($mode, $lines)->assertCreated()->json('data.id');
    test()->postJson("/v1/sale/sales/{$saleId}/validate", ['version' => 1])->assertNoContent();

    return $saleId;
}

it('keeps the sources of a counter draft and renders them in the unit sold in', function (): void {
    $response = sourcedDraft('counter', [[$this->rice, 4, [sourceAt($this->main, 3), sourceAt($this->spare, 1)]]])->assertCreated();

    expect($response->json('data.lines.0.sources'))->toHaveCount(2)
        ->and($response->json('data.lines.0.sources.0'))->toMatchArray([
            'stock_location_id'  => $this->main->id,
            'quantity'           => 3,
            'delivered_quantity' => 0,
        ])
        ->and($response->json('data.lines.0.sources.1.stock_location_id'))->toBe($this->spare->id)
        ->and($response->json('data.lines.0.preferred_sources'))->toBe([]);
});

it('replaces the sources with the draft', function (): void {
    $saleId = (string) sourcedDraft('counter', [[$this->rice, 4, [sourceAt($this->main, 4)]]])->assertCreated()->json('data.id');

    $this->putJson("/v1/sale/sales/{$saleId}?response=resource&include=lines.sources", [
        'customer_id' => $this->customer->id,
        'mode'        => 'counter',
        'version'     => 1,
        'lines'       => pricedSaleLines([['catalog_item_id' => $this->rice->id, 'unit_code' => 'kg', 'quantity' => 4, 'sources' => [sourceAt($this->spare, 4)]]], $this->retail->id),
    ])->assertOk()->assertJsonPath('data.lines.0.sources.0.stock_location_id', $this->spare->id);

    expect(SaleLineSource::query()->count())->toBe(1);
});

it('keeps the preferred sources of a progress billing draft and refuses its sources', function (): void {
    sourcedDraft('progress_billing', [[$this->rice, 4, null, [sourceAt($this->main, 2)]]])
        ->assertCreated()
        ->assertJsonPath('data.lines.0.preferred_sources.0.quantity', 2)
        ->assertJsonPath('data.lines.0.sources', []);

    sourcedDraft('progress_billing', [[$this->rice, 4, [sourceAt($this->main, 4)]]])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'sale.sources_not_accepted');
});

it('refuses preferred sources outside progress billing', function (string $mode): void {
    sourcedDraft($mode, [[$this->rice, 4, null, [sourceAt($this->main, 2)]]])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'sale.preferred_sources_not_accepted');
})->with(['counter', 'bill_and_hold']);

it('refuses sources on an item that does not track stock', function (): void {
    $water = saleStockedVariant('Water', $this->retail->id, isTracked: false);

    sourcedDraft('counter', [[$water, 1, [sourceAt($this->main, 1)]]])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'sale.sources_on_untracked_items');
});

it('refuses a source in an inactive warehouse', function (): void {
    $closed = saleWarehouse('Closed', isActive: false);

    sourcedDraft('counter', [[$this->rice, 1, [sourceAt($closed, 1)]]])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'sale.warehouses_unavailable')
        ->assertJsonPath('context.stock_location_ids', [$closed->id]);
});

it('lets inventory refuse a warehouse closed after the draft, on the source that named it', function (): void {
    $saleId = (string) sourcedDraft('counter', [[$this->rice, 1, [sourceAt($this->main, 1)]]])->assertCreated()->json('data.id');
    InventoryLocation::query()->where('external_id', $this->main->id)->update(['is_active' => false]);

    $this->postJson("/v1/sale/sales/{$saleId}/validate", ['version' => 1])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['lines.0.sources.0.stock_location_id']);
});

it('refuses sources or preferred sources adding up to more than the line', function (): void {
    sourcedDraft('counter', [[$this->rice, 2, [sourceAt($this->main, 2), sourceAt($this->spare, 1)]]])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'sale.sources_exceed_lines');

    sourcedDraft('progress_billing', [[$this->rice, 2, null, [sourceAt($this->main, 3)]]])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'sale.preferred_sources_exceed_lines');
});

it('refuses a warehouse twice on a line and a lot twice on a source', function (): void {
    $lot = saleStockLot($this->rice, $this->main, 1);

    sourcedDraft('counter', [[$this->rice, 2, [sourceAt($this->main, 1), sourceAt($this->main, 1, [$lot->id, $lot->id])]]])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['lines.0.sources.1.stock_location_id', 'lines.0.sources.1.stock_ids']);
});

it('lets a draft leave lines unsourced but refuses to validate them', function (): void {
    $saleId = (string) sourcedDraft('counter', [[$this->rice, 4, [sourceAt($this->main, 3)]]])->assertCreated()->json('data.id');

    $this->postJson("/v1/sale/sales/{$saleId}/validate", ['version' => 1])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'sale.sources_incomplete');
});

it('validates a sale whose sources the stock covers, moving nothing', function (string $mode): void {
    $saleId = validatedSourcedSale($mode, [[$this->rice, 8, [sourceAt($this->main, 5), sourceAt($this->spare, 3)]]]);

    expect(Sale::query()->findOrFail($saleId)->status->value)->toBe('approved')
        ->and(saleStockInKg($this->rice, $this->main))->toBe(5.0)
        ->and(saleStockInKg($this->rice, $this->main, 'blocked'))->toBe(0.0);
})->with(['counter', 'bill_and_hold']);

it('refuses to validate a sale the stock does not cover, naming every line and warehouse short', function (string $mode): void {
    $beans = saleStockedVariant('Beans', $this->retail->id);
    saleStockLot($beans, $this->spare, 1);
    $saleId = (string) sourcedDraft($mode, [
        [$this->rice, 9, [sourceAt($this->main, 6), sourceAt($this->spare, 3)]],
        [$beans, 2, [sourceAt($this->spare, 2)]],
    ])->assertCreated()->json('data.id');

    $response = $this->postJson("/v1/sale/sales/{$saleId}/validate", ['version' => 1])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'sale.stock_short');

    expect($response->json('context.shortages'))->toHaveCount(2)
        ->and($response->json('context.shortages.0'))->toMatchArray([
            'position'          => 1,
            'stock_location_id' => $this->main->id,
            'unit_code'         => 'kg',
            'blocked'           => false,
        ])
        ->and($response->json('context.shortages.1'))->toMatchArray(['position' => 2, 'stock_location_id' => $this->spare->id]);
})->with(['counter', 'bill_and_hold']);

it('points a refused lot at the source that named it', function (): void {
    $other = saleStockLot($this->rice, $this->spare, 1);
    $saleId = (string) sourcedDraft('counter', [[$this->rice, 1, [sourceAt($this->main, 1, [$other->id])]]])->assertCreated()->json('data.id');

    $this->postJson("/v1/sale/sales/{$saleId}/validate", ['version' => 1])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['lines.0.sources.0.stock_ids']);
});

it('changes the sources of an approved sale and keeps its approval', function (): void {
    $saleId = validatedSourcedSale('counter', [[$this->rice, 4, [sourceAt($this->main, 4)]]]);
    $lineId = Sale::query()->findOrFail($saleId)->lines()->value('id');

    $this->putJson("/v1/sale/sales/{$saleId}/sources?response=resource&include=lines.sources", [
        'lines' => [['sale_line_id' => $lineId, 'sources' => [sourceAt($this->main, 1), sourceAt($this->spare, 3)]]],
    ])->assertOk()
        ->assertJsonPath('data.status', 'approved')
        ->assertJsonPath('data.version', 1)
        ->assertJsonPath('data.lines.0.sources.1.quantity', 3);

    expect(SaleTransition::query()->where('sale_id', $saleId)->orderBy('id')->pluck('event')->map->value->all())->toBe(['create', 'validate', 'change_sources']);
});

it('refuses new sources that do not cover the line or the stock', function (): void {
    $saleId = validatedSourcedSale('counter', [[$this->rice, 8, [sourceAt($this->main, 5), sourceAt($this->spare, 3)]]]);
    $lineId = Sale::query()->findOrFail($saleId)->lines()->value('id');
    $change = fn (array $sources): TestResponse => $this->putJson("/v1/sale/sales/{$saleId}/sources", ['lines' => [['sale_line_id' => $lineId, 'sources' => $sources]]]);

    $change([sourceAt($this->main, 5)])->assertUnprocessable()->assertJsonPath('code', 'sale.sources_incomplete');
    $change([sourceAt($this->spare, 8), sourceAt($this->main, 0)])->assertJsonValidationErrors(['lines.0.sources.1.quantity']);
    $change([sourceAt($this->spare, 8)])->assertUnprocessable()->assertJsonPath('code', 'sale.stock_short');

    expect(SaleLineSource::query()->where('stock_location_id', $this->main->id)->value('quantity'))->toBeGreaterThan(0);
});

it('refuses to change sources on a draft, on a progress billing sale, or without the permission', function (): void {
    $draftId = (string) sourcedDraft('counter', [[$this->rice, 4, [sourceAt($this->main, 4)]]])->json('data.id');
    $draftLineId = Sale::query()->findOrFail($draftId)->lines()->value('id');
    $this->putJson("/v1/sale/sales/{$draftId}/sources", ['lines' => [['sale_line_id' => $draftLineId, 'sources' => [sourceAt($this->spare, 4)]]]])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'sale.sources_not_changeable');

    $progressId = validatedSourcedSale('progress_billing', [[$this->rice, 4]]);
    $progressLineId = Sale::query()->findOrFail($progressId)->lines()->value('id');
    $this->putJson("/v1/sale/sales/{$progressId}/sources", ['lines' => [['sale_line_id' => $progressLineId, 'sources' => [sourceAt($this->spare, 4)]]]])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'sale.sources_decided_by_fulfillments');

    $this->authenticateTaxMember(array_values(array_diff(SALE_SOURCES_PERMISSIONS, ['sale_sale.change_sources'])));
    app('auth')->forgetGuards();
    $this->putJson("/v1/sale/sales/{$draftId}/sources", ['lines' => [['sale_line_id' => $draftLineId, 'sources' => [sourceAt($this->spare, 4)]]]])
        ->assertForbidden();
});

it('refuses a line of another sale', function (): void {
    $saleId = validatedSourcedSale('counter', [[$this->rice, 4, [sourceAt($this->main, 4)]]]);
    $otherId = validatedSourcedSale('counter', [[$this->rice, 1, [sourceAt($this->main, 1)]]]);
    $otherLineId = Sale::query()->findOrFail($otherId)->lines()->value('id');

    $this->putJson("/v1/sale/sales/{$saleId}/sources", ['lines' => [['sale_line_id' => $otherLineId, 'sources' => [sourceAt($this->main, 1)]]]])
        ->assertJsonValidationErrors(['lines.0.sale_line_id']);
});

it('checks the stock again at approval', function (): void {
    $this->authenticateTaxMember(array_values(array_diff(SALE_SOURCES_PERMISSIONS, ['sale_sale.approve'])));
    app('auth')->forgetGuards();
    $saleId = (string) $this->postJson('/v1/sale/sales?response=resource', [
        'customer_id'              => $this->customer->id,
        'mode'                     => 'counter',
        'required_payment_percent' => 50,
        'payment_due_date'         => now()->addDays(30)->toDateString(),
        'lines'                    => pricedSaleLines([['catalog_item_id' => $this->rice->id, 'unit_code' => 'kg', 'quantity' => 4, 'sources' => [sourceAt($this->main, 4)]]], $this->retail->id),
    ])->assertCreated()->json('data.id');
    $this->postJson("/v1/sale/sales/{$saleId}/validate", ['version' => 1])->assertNoContent();
    expect(Sale::query()->findOrFail($saleId)->status->value)->toBe('waiting_approval');

    InventoryStock::query()->update(['remaining' => 0, 'quantity' => 0]);
    $this->authenticateTaxMember(SALE_SOURCES_PERMISSIONS);
    app('auth')->forgetGuards();

    $this->postJson("/v1/sale/sales/{$saleId}/approve")
        ->assertUnprocessable()
        ->assertJsonPath('code', 'sale.stock_short');
});
