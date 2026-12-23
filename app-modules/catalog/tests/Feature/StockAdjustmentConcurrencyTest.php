<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Lahatre\Catalog\Data\StockAdjustmentData;
use Lahatre\Catalog\Exceptions\StockAdjustmentException;
use Lahatre\Catalog\Models\CatalogItem;
use Lahatre\Catalog\Models\Product;
use Lahatre\Catalog\Models\StockAdjustment;
use Lahatre\Catalog\Models\StockAdjustmentLine;
use Lahatre\Catalog\Models\StockLocation;
use Lahatre\Catalog\Services\StockAdjustmentService;
use Lahatre\Catalog\Tests\Concerns\InteractsWithCatalogTenantContext;
use Lahatre\Inventory\Contracts\InventoryInterface;
use Lahatre\Inventory\Models\InventoryStock;
use Lahatre\Master\Models\Currency;
use Lahatre\Master\Models\Unit;
use Lahatre\Master\Models\UnitGroup;
use Lahatre\Master\Support\UnitCache;
use Tests\Concerns\CommitsToTheDatabase;

uses(CommitsToTheDatabase::class, InteractsWithCatalogTenantContext::class);

/**
 * Runs $work in a forked process with its own database connection and writes what it returns to $resultFile.
 *
 * @param  Closure(): string  $work
 */
function forkStockAdjustmentWork(Closure $work, string $resultFile): int
{
    $pid = pcntl_fork();

    if ($pid === -1) {
        throw new RuntimeException('Unable to fork the stock adjustment process.');
    }

    if ($pid === 0) {
        try {
            DB::purge();
            file_put_contents($resultFile, $work());
            exit(0);
        } catch (Throwable $exception) {
            file_put_contents($resultFile, $exception::class.': '.$exception->getMessage());
            exit(1);
        }
    }

    return $pid;
}

it('makes the second of two adjustments sent at once see the first', function (int $onHand, string $mode, array $line, string $second, int $expected): void {
    $this->initializeCatalogTenantContext();
    $group = UnitGroup::factory()->create(['organization_id' => null]);
    $unit = Unit::factory()->create(['organization_id' => null, 'group_id' => $group->id, 'ratio' => 1]);
    app(UnitCache::class)->rewarmUnits();
    Currency::query()->firstOrCreate(['code' => 'XOF'], ['symbol' => 'F', 'precision' => 0]);
    $location = StockLocation::factory()->create(['organization_id' => $this->organizationId]);
    $product = Product::factory()->create(['organization_id' => $this->organizationId]);
    $variant = createCatalogProductVariant(['organization_id' => $this->organizationId, 'product_id' => $product->id], ['organization_id' => $this->organizationId, 'unit_group_id' => $group->id]);
    $inventory = app(InventoryInterface::class);
    $inventoryLocation = $inventory->createLocation($location);
    $inventoryItem = $inventory->createItem(CatalogItem::query()->findOrFail($variant->id));
    if ($onHand > 0) {
        InventoryStock::factory()->create([
            'organization_id' => $this->organizationId, 'item_id' => $inventoryItem->id, 'location_id' => $inventoryLocation->id,
            'quantity'        => $onHand, 'remaining' => $onHand, 'unit_cost' => 100, 'currency_code' => 'XOF', 'base_unit_code' => $unit->code,
        ]);
    }

    $directory = storage_path('framework/testing/stock-adjustment-'.Str::uuid7());
    File::ensureDirectoryExists($directory);
    $signal = fn (string $name): int|false => file_put_contents("{$directory}/{$name}", '1');
    $waitFor = function (string $name) use ($directory): void {
        $deadline = microtime(true) + 10;

        while (!file_exists("{$directory}/{$name}")) {
            if (microtime(true) > $deadline) {
                throw new RuntimeException("Timed out waiting for {$name}.");
            }

            usleep(10_000);
        }
    };
    $adjust = fn (): StockAdjustment => app(StockAdjustmentService::class)->create(StockAdjustmentData::fromArray([
        'mode'   => $mode,
        'reason' => 'Two people at once',
        'lines'  => [$line + ['stock_location_id' => $location->id, 'catalog_item_id' => $variant->id, 'unit_code' => $unit->code]],
    ]));

    DB::disconnect();
    $pids = [
        forkStockAdjustmentWork(function () use ($adjust, $signal, $waitFor): string {
            DB::transaction(function () use ($adjust, $signal, $waitFor): void {
                $adjust();
                $signal('first-adjusted');
                $waitFor('second-started');
                usleep(300_000);
            });

            return 'adjusted';
        }, "{$directory}/first"),
        forkStockAdjustmentWork(function () use ($adjust, $signal, $waitFor): string {
            $waitFor('first-adjusted');
            $signal('second-started');

            try {
                return 'adjusted from '.StockAdjustmentLine::query()->where('stock_adjustment_id', $adjust()->id)->sole()->quantity_before;
            } catch (StockAdjustmentException $exception) {
                return $exception->context()['errors'][0]['code'];
            }
        }, "{$directory}/second"),
    ];

    foreach ($pids as $pid) {
        pcntl_waitpid($pid, $status);
    }

    DB::reconnect();
    $results = [file_get_contents("{$directory}/first"), file_get_contents("{$directory}/second")];
    File::deleteDirectory($directory);

    expect($results)->toBe(['adjusted', $second])
        ->and((int) InventoryStock::query()->where('location_id', $inventoryLocation->id)->sum('on_hand'))->toBe($expected);
})->with([
    'the same count, goods found'      => [10, 'absolute', ['quantity' => 12, 'expected_quantity' => 10], 'stock_changed', 12],
    'the same count where nothing was' => [0, 'absolute', ['quantity' => 12, 'expected_quantity' => 0, 'total_cost' => '600'], 'stock_changed', 12],
    'one more each'                    => [10, 'relative', ['quantity' => 1], 'adjusted from 11', 12],
    'one fewer each'                   => [10, 'relative', ['quantity' => -1], 'adjusted from 9', 8],
]);
