<?php

declare(strict_types=1);

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Support\Testing\Fakes\QueueFake;
use Illuminate\Testing\TestResponse;
use Lahatre\Billing\Enums\PlanVersionStatus;
use Lahatre\Billing\Models\PlanVersion;
use Lahatre\Billing\Models\PlanVersionFeature;
use Lahatre\Billing\Models\Subscription;
use Lahatre\Billing\Registries\FeatureRegistry;
use Lahatre\Catalog\Models\CatalogItem;
use Lahatre\Catalog\Models\CatalogItemPrice;
use Lahatre\Catalog\Models\PriceLevel;
use Lahatre\Catalog\Models\Product;
use Lahatre\Catalog\Models\ProductVariant;
use Lahatre\Catalog\Models\StockLocation;
use Lahatre\Iam\Jobs\SendLoginCode;
use Lahatre\Inventory\Contracts\InventoryInterface;
use Lahatre\Inventory\Data\InventoryItemConfigurationData;
use Lahatre\Inventory\Data\InventoryLocationConfigurationData;
use Lahatre\Inventory\Models\InventoryItem;
use Lahatre\Inventory\Models\InventoryStock;
use Lahatre\Master\Contracts\MasterInterface;
use Lahatre\Master\Models\Currency;
use Lahatre\Sale\Models\FulfillmentLine;
use Lahatre\Sale\Models\Sale;
use Lahatre\Sale\Models\SaleLine;
use Lahatre\Sale\Models\SaleLineSource;
use Lahatre\Shared\Support\ModelFinder;
use Pest\TestSuite;
use Symfony\Component\Finder\SplFileInfo;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind a different classes or traits.
|
*/

pest()->extend(TestCase::class)
 // ->use(Illuminate\Foundation\Testing\RefreshDatabase::class)
    ->in('Feature', 'Unit', '../app-modules/*/tests');

// the response selection package runs on its own bare application (Orchestra Testbench)
pest()->extend(Lahatre\ResponseSelection\Tests\TestCase::class)
    ->in('../packages/response-selection/tests');

pest()->extend(Lahatre\Sentinel\Tests\TestCase::class)
    ->in('../packages/sentinel/tests');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

// expect()->extend('toBeOne', fn() => $this->toBe(1));

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

/**
 * Get all application and module models.
 *
 * @return array<int, string>
 */
function getAllModels(): array
{
    return ModelFinder::getAllModels();
}

function currentTestCase(): TestCase
{
    $testCase = TestSuite::getInstance()->test;

    if (!$testCase instanceof TestCase) {
        throw new RuntimeException('No active test case is available.');
    }

    return $testCase;
}

/**
 * Resolve a fully qualified class name from a PHP file.
 */
function resolveFullyQualifiedClassName(SplFileInfo $file): ?string
{
    $content = $file->getContents();

    if (!preg_match('/^namespace\s+([^;]+);/m', $content, $namespaceMatches)) {
        return null;
    }

    if (!preg_match('/^(?:(?:abstract|final|readonly)\s+)*class\s+([A-Za-z_][A-Za-z0-9_]*)/m', $content, $classMatches)) {
        return null;
    }

    return $namespaceMatches[1].'\\'.$classMatches[1];
}

/**
 * Create the explicit CatalogItem/ProductVariant identity pair used by catalog tests.
 *
 * @param  array<string, mixed>  $variantAttributes
 * @param  array<string, mixed>  $catalogItemAttributes
 */
function createCatalogProductVariant(
    array $variantAttributes = [],
    array $catalogItemAttributes = [],
): ProductVariant {
    $organizationId = $catalogItemAttributes['organization_id']
        ?? $variantAttributes['organization_id']
        ?? currentOrganizationId();

    $catalogItem = CatalogItem::factory()->create([
        ...$catalogItemAttributes,
        'organization_id' => $organizationId,
    ]);

    return ProductVariant::factory()->forCatalogItem($catalogItem)->create([
        ...$variantAttributes,
        'organization_id' => $organizationId,
    ]);
}

/**
 * Fills a missing level with the default and a missing amount with the catalog price ("0" if none).
 *
 * @param  list<array<string, mixed>>  $lines
 * @return list<array<string, mixed>>
 */
function pricedSaleLines(array $lines, string $defaultPriceLevelId): array
{
    $master = app(MasterInterface::class);

    return array_map(function (mixed $line) use ($defaultPriceLevelId, $master): mixed {
        if (!is_array($line)) {
            return $line;
        }

        $line['price_level_id'] ??= $defaultPriceLevelId;

        if (!array_key_exists('unit_amount', $line)) {
            $level = Str::isUuid((string) $line['price_level_id']) ? PriceLevel::withTrashed()->find($line['price_level_id']) : null;
            $unit = $master->units(collect([(string) ($line['unit_code'] ?? '')]))->first();
            $amount = $level === null || $unit === null ? null : CatalogItemPrice::query()
                ->where('price_level_id', $level->id)
                ->where('catalog_item_id', is_string($line['catalog_item_id'] ?? null) && Str::isUuid($line['catalog_item_id']) ? $line['catalog_item_id'] : null)
                ->where('unit_id', $unit->id)
                ->value('amount');
            $line['unit_amount'] = $amount === null ? '0' : $master->fromMinor((string) $amount, $level->currency_code);
        }

        return $line;
    }, $lines);
}

/** Authenticate through the real email challenge endpoints with delivery faked. */
function loginWithEmailCode(string $email): TestResponse
{
    Queue::fake();
    $response = currentTestCase()->withHeader('Authorization', '')->postJson('/v1/auth/email-challenges', ['email' => $email])->assertOk();
    $job = queuedLoginCodes()->last();

    return currentTestCase()->postJson('/v1/auth/email-challenge-verifications', [
        'challenge_id' => $response->json('challenge_id'), 'code' => $job->code,
    ]);
}

/** @return Collection<int, SendLoginCode> */
function queuedLoginCodes(): Collection
{
    $queue = Queue::getFacadeRoot();
    if (!$queue instanceof QueueFake) {
        throw new LogicException('Login code delivery must be faked in this test.');
    }

    return $queue->pushed(SendLoginCode::class);
}

/**
 * Gives the organization a running subscription to a plan granting these features, and turns the feature checks on.
 *
 * @param  array<string, array{allowance?: int|null, values?: list<string>}>  $grants
 */
function subscribeOrganizationTo(string $organizationId, array $grants): PlanVersion
{
    config(['billing.entitlements_enforced' => true]);
    Currency::query()->firstOrCreate(['code' => 'USD'], ['symbol' => '$', 'precision' => 2]);
    $version = PlanVersion::factory()->create(['status' => PlanVersionStatus::Published, 'published_at' => now()]);

    foreach ($grants as $featureKey => $grant) {
        PlanVersionFeature::factory()->create([
            'plan_version_id' => $version->id,
            'feature_key'     => $featureKey,
            'feature_type'    => app(FeatureRegistry::class)->get($featureKey)->type,
            'allowance'       => $grant['allowance'] ?? null,
            'values'          => $grant['values'] ?? null,
        ]);
    }

    Subscription::factory()->create([
        'organization_id' => $organizationId,
        'plan_version_id' => $version->id,
        'starts_at'       => now()->subDay()->startOfSecond(),
        'ends_at'         => now()->addYear()->startOfSecond(),
    ]);

    return $version;
}

/** A warehouse of the current organization with its inventory location. */
function saleWarehouse(string $name, bool $isActive = true): StockLocation
{
    $location = StockLocation::factory()->create(['organization_id' => currentOrganizationId(), 'name' => $name]);
    app(InventoryInterface::class)->createLocation($location, InventoryLocationConfigurationData::fromArray(['is_active' => $isActive]));

    return $location;
}

/** A variant sold per kg, or in the unit given, at the given price level, its stock tracked unless told otherwise. */
function saleStockedVariant(string $name, string $priceLevelId, int $amount = 1000, bool $isTracked = true, string $unitCode = 'kg'): ProductVariant
{
    $organizationId = currentOrganizationId();
    $product = Product::factory()->create(['organization_id' => $organizationId, 'name' => $name]);
    $variant = createCatalogProductVariant(
        ['organization_id' => $organizationId, 'product_id' => $product->id],
        ['organization_id' => $organizationId, 'unit_group_id' => app(MasterInterface::class)->unit($unitCode)->group_id],
    );
    app(InventoryInterface::class)->createItem(
        CatalogItem::query()->findOrFail($variant->id),
        InventoryItemConfigurationData::fromArray(['stock_tracking_enabled' => $isTracked]),
    );
    CatalogItemPrice::factory()->create([
        'organization_id' => $organizationId,
        'catalog_item_id' => $variant->id,
        'price_level_id'  => $priceLevelId,
        'unit_id'         => app(MasterInterface::class)->unit($unitCode)->id,
        'amount'          => $amount,
    ]);

    return $variant;
}

/** A lot of the variant in the warehouse, the quantity in kg or in the unit given. */
function saleStockLot(ProductVariant $variant, StockLocation $warehouse, int $amount, ?int $totalCost = null, string $unitCode = 'kg'): InventoryStock
{
    $item = InventoryItem::query()->where('itemable_id', $variant->id)->firstOrFail();
    $quantity = (int) app(MasterInterface::class)->convertUnit((string) $amount, $unitCode, $item->base_unit_code);
    Currency::query()->firstOrCreate(['code' => 'XOF'], ['symbol' => 'F', 'precision' => 0]);

    return InventoryStock::factory()->create([
        'organization_id' => currentOrganizationId(),
        'item_id'         => $item->id,
        'location_id'     => $warehouse->inventoryLocation()->firstOrFail()->id,
        'quantity'        => $quantity,
        'remaining'       => $quantity,
        'unit_cost'       => 1,
        'total_cost'      => $totalCost ?? $quantity,
        'currency_code'   => 'XOF',
    ]);
}

/** What the warehouse holds of the variant in kg: available, and blocked. */
function saleStockInKg(ProductVariant $variant, StockLocation $warehouse, string $column = 'remaining'): float
{
    $item = InventoryItem::query()->where('itemable_id', $variant->id)->firstOrFail();
    $base = (string) InventoryStock::query()
        ->where('item_id', $item->id)
        ->where('location_id', $warehouse->inventoryLocation()->firstOrFail()->id)
        ->sum($column);

    return (float) app(MasterInterface::class)->convertUnit($base, $item->base_unit_code, 'kg');
}

/**
 * An approved sale to the test's customer at its retail level; each line is [variant, kg, [[warehouse, kg, chosen lot], ...], another unit than kg].
 *
 * @param  list<array{0: ProductVariant, 1: int, 2?: list<array{0: StockLocation, 1: int, 2?: InventoryStock}>, 3?: string}>  $lines
 */
function approvedSaleWithSources(string $mode, array $lines): Sale
{
    $saleId = (string) test()->postJson('/v1/sale/sales?response=resource', [
        'customer_id' => test()->customer->id,
        'mode'        => $mode,
        'lines'       => pricedSaleLines(array_map(fn (array $line): array => array_filter([
            'catalog_item_id' => $line[0]->id,
            'unit_code'       => $line[3] ?? 'kg',
            'quantity'        => $line[1],
            'sources'         => isset($line[2]) ? array_map(fn (array $source): array => ['stock_location_id' => $source[0]->id, 'quantity' => $source[1], 'stock_ids' => isset($source[2]) ? [$source[2]->id] : null], $line[2]) : null,
        ], fn (mixed $value): bool => $value !== null), $lines), test()->retail->id),
    ])->assertCreated()->json('data.id');
    test()->postJson("/v1/sale/sales/{$saleId}/validate", ['version' => 1])->assertNoContent();

    return Sale::query()->findOrFail($saleId);
}

function confirmedSaleWithSources(string $mode, array $lines): Sale
{
    $sale = approvedSaleWithSources($mode, $lines);
    test()->postJson("/v1/sale/sales/{$sale->id}/confirm")->assertNoContent();

    return $sale->refresh();
}

function lineOf(Sale $sale, ProductVariant $variant): SaleLine
{
    return SaleLine::query()->where('sale_id', $sale->id)->where('catalog_item_id', $variant->id)->firstOrFail();
}

/** @param list<array{0: SaleLine, 1: StockLocation|null, 2: int, 3?: list<InventoryStock>}> $lines [sale line, warehouse, kg, chosen lots] */
function draftFulfillment(Sale $sale, array $lines): TestResponse
{
    return test()->postJson("/v1/sale/sales/{$sale->id}/fulfillments?response=resource&include=lines", [
        'lines' => array_map(fn (array $line): array => array_filter([
            'sale_line_id'      => $line[0]->id,
            'stock_location_id' => $line[1]?->id,
            'quantity'          => $line[2],
            'stock_ids'         => isset($line[3]) ? array_map(fn (InventoryStock $lot): string => $lot->id, $line[3]) : null,
        ], fn (mixed $value): bool => $value !== null), $lines),
    ]);
}

function fulfillmentGesture(Sale $sale, string $fulfillmentId, string $gesture, array $body = []): TestResponse
{
    return test()->postJson("/v1/sale/sales/{$sale->id}/fulfillments/{$fulfillmentId}/{$gesture}?response=resource", $body);
}

/**
 * Readies a draft and hands it over, some goods lost on the way.
 *
 * @param  list<array{0: StockLocation|null, 1: int, 2?: InventoryStock}>  $losses  kg lost per warehouse of the fulfillment, of a lot when named
 */
function completedWithLosses(Sale $sale, array $lines, array $losses, string $reason = 'Broken on the way'): TestResponse
{
    $fulfillmentId = (string) draftFulfillment($sale, $lines)->assertCreated()->json('data.id');
    fulfillmentGesture($sale, $fulfillmentId, 'ready')->assertOk();

    return test()->postJson("/v1/sale/sales/{$sale->id}/fulfillments/{$fulfillmentId}/complete?response=resource&include=lines", [
        'loss_reason' => $reason,
        'losses'      => array_map(fn (array $loss): array => [
            'fulfillment_line_id' => FulfillmentLine::query()->where('fulfillment_id', $fulfillmentId)->where('stock_location_id', $loss[0]?->id)->value('id'),
            'stock_id'            => ($loss[2] ?? null)?->id,
            'quantity'            => $loss[1],
        ], $losses),
    ]);
}

function completedFulfillment(Sale $sale, array $lines): string
{
    $fulfillmentId = (string) draftFulfillment($sale, $lines)->assertCreated()->json('data.id');
    fulfillmentGesture($sale, $fulfillmentId, 'ready')->assertOk();
    fulfillmentGesture($sale, $fulfillmentId, 'complete')->assertOk();

    return $fulfillmentId;
}

/** @return array{remaining: float, blocked: float} */
function riceAt(StockLocation $warehouse): array
{
    return [
        'remaining' => saleStockInKg(test()->rice, $warehouse),
        'blocked'   => saleStockInKg(test()->rice, $warehouse, 'blocked'),
    ];
}

/** @param list<array{0: StockLocation, 1: int}> $sources */
function changeHeldSources(Sale $sale, SaleLine $line, array $sources): TestResponse
{
    return test()->putJson("/v1/sale/sales/{$sale->id}/sources", [
        'lines' => [['sale_line_id' => $line->id, 'sources' => array_map(fn (array $source): array => ['stock_location_id' => $source[0]->id, 'quantity' => $source[1]], $sources)]],
    ]);
}

function sourceOf(SaleLine $line, StockLocation $warehouse): ?SaleLineSource
{
    return SaleLineSource::query()->where('sale_line_id', $line->id)->where('stock_location_id', $warehouse->id)->first();
}
