<?php

declare(strict_types=1);

namespace Lahatre\Catalog\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Lahatre\Catalog\Enums\CatalogItemType;
use Lahatre\Catalog\Models\CatalogItem;
use Lahatre\Catalog\Models\ProductVariant;
use Lahatre\Catalog\Models\StockAdjustment;
use Lahatre\Catalog\Models\StockAdjustmentLine;
use Lahatre\Catalog\Models\StockLocation;
use Lahatre\Master\Models\Currency;
use Lahatre\Master\Models\Unit;
use Lahatre\Master\Models\UnitGroup;

/**
 * @extends Factory<StockAdjustmentLine>
 */
class StockAdjustmentLineFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $organizationId = currentOrganizationId();
        $unitGroup = UnitGroup::factory()->create(['organization_id' => null]);
        $unit = Unit::factory()->create([
            'organization_id' => null,
            'group_id'        => $unitGroup->id,
            'ratio'           => 1,
        ]);
        $catalogItem = CatalogItem::factory()->create([
            'organization_id' => $organizationId,
            'unit_group_id'   => $unitGroup->id,
        ]);
        $productVariant = ProductVariant::factory()
            ->forCatalogItem($catalogItem)
            ->create();

        return [
            'id'                  => (string) Str::uuid7(),
            'organization_id'     => $organizationId,
            'stock_adjustment_id' => StockAdjustment::factory(['organization_id' => $organizationId]),
            'stock_location_id'   => StockLocation::factory(['organization_id' => $organizationId]),
            'catalog_item_type'   => CatalogItemType::ProductVariant,
            'catalog_item_id'     => $productVariant->id,
            'position'            => 0,
            'quantity_before'     => 10,
            'quantity_after'      => 9,
            'display_unit_code'   => $unit->code,
            'cost'                => -100,
            'currency_code'       => Currency::query()->firstOrCreate(['code' => 'XOF'], ['symbol' => 'F', 'precision' => 0])->code,
        ];
    }
}
