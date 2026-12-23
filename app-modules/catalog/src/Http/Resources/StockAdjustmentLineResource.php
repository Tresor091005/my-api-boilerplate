<?php

declare(strict_types=1);

namespace Lahatre\Catalog\Http\Resources;

use Illuminate\Database\Eloquent\Model;
use Lahatre\Catalog\Http\Resources\Fields\StockAdjustmentLineAmounts;
use Lahatre\Catalog\Http\Resources\Resolvers\StockableItemResolver;
use Lahatre\ResponseSelection\ApiResource;
use Lahatre\ResponseSelection\ResourceDefinition;

class StockAdjustmentLineResource extends ApiResource
{
    protected static function define(ResourceDefinition $resource): void
    {
        $resource
            ->field('id')
            ->field('stock_location_id')
            ->field('catalog_item_type')
            ->field('catalog_item_id')
            ->field('position')
            ->field('quantity_before', columns: ['quantity_before', 'display_unit_code'], computedBy: StockAdjustmentLineAmounts::class)
            ->field('quantity_change', columns: ['quantity_before', 'quantity_after', 'display_unit_code'], computedBy: StockAdjustmentLineAmounts::class)
            ->field('quantity_after', columns: ['quantity_after', 'display_unit_code'], computedBy: StockAdjustmentLineAmounts::class)
            ->field('unit_code', columns: ['display_unit_code'], computedBy: fn (Model $line): ?string => $line->getAttribute('display_unit_code'))
            ->field('cost', columns: ['cost', 'currency_code'], computedBy: StockAdjustmentLineAmounts::class)
            ->field('currency_code')
            ->include('item', StockableItemResolver::class)
            ->include('stock_location', StockLocationResource::class);
    }
}
