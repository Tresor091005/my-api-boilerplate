<?php

declare(strict_types=1);

namespace Lahatre\Sale\Http\Resources;

use Illuminate\Database\Eloquent\Model;
use Lahatre\Master\Contracts\MasterInterface;
use Lahatre\ResponseSelection\ApiResource;
use Lahatre\ResponseSelection\ResourceDefinition;

/**
 * The quantity stays in the base unit, since what a lot gave may not be a whole number of the unit
 * sold in; `total_cost` is in minor units.
 */
class SaleReturnLineOriginResource extends ApiResource
{
    protected static function define(ResourceDefinition $resource): void
    {
        $resource
            ->field('id')
            ->field('fulfillment_id', relations: ['fulfillmentLine'], computedBy: fn (Model $origin): string => $origin->getRelation('fulfillmentLine')->fulfillment_id)
            ->field('fulfillment_line_id')
            // the lot the goods had left from
            ->field('stock_id', relations: ['outMovement'], computedBy: fn (Model $origin): ?string => $origin->getRelation('outMovement')?->stock_id)
            ->field('quantity')
            ->field('base_unit_code', relations: ['fulfillmentLine.saleLine'], computedBy: fn (Model $origin): string => self::baseUnitCode($origin))
            ->field('total_cost')
            ->field('created_at')
            ->field('updated_at');
    }

    private static function baseUnitCode(Model $origin): string
    {
        $master = app(MasterInterface::class);
        $soldIn = $master->unit($origin->getRelation('fulfillmentLine')->getRelation('saleLine')->display_unit_code);

        return $master->baseUnit($soldIn->group_id)->code;
    }
}
