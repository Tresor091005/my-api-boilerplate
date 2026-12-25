<?php

declare(strict_types=1);

namespace Lahatre\Sale\Http\Resources;

use Illuminate\Database\Eloquent\Model;
use Lahatre\Master\Contracts\MasterInterface;
use Lahatre\ResponseSelection\ApiResource;
use Lahatre\ResponseSelection\ResourceDefinition;
use Lahatre\Sale\Models\SaleLine;

/** The quantity is stored in the sale line's base unit and rendered in the unit it is sold in; `total_cost` is in minor units. */
class SaleReturnLineResource extends ApiResource
{
    protected static function define(ResourceDefinition $resource): void
    {
        $resource
            ->field('id')
            ->field('sale_line_id')
            ->field('stock_location_id')
            ->field('fulfillment_id')
            ->field('stock_id')
            ->field('quantity', columns: ['quantity'], relations: ['saleLine'], computedBy: fn (Model $line): int => (int) app(MasterInterface::class)->convertUnitFromBase((string) $line->getAttribute('quantity'), self::saleLine($line)->display_unit_code)['amount'])
            ->field('unit_code', relations: ['saleLine'], computedBy: fn (Model $line): string => self::saleLine($line)->display_unit_code)
            ->field('total_cost')
            ->field('created_at')
            ->field('updated_at')
            ->include('origins', SaleReturnLineOriginResource::class);
    }

    private static function saleLine(Model $line): SaleLine
    {
        /** @var SaleLine */
        return $line->getRelation('saleLine');
    }
}
