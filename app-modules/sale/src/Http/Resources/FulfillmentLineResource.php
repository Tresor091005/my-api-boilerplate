<?php

declare(strict_types=1);

namespace Lahatre\Sale\Http\Resources;

use Illuminate\Database\Eloquent\Model;
use Lahatre\Master\Contracts\MasterInterface;
use Lahatre\ResponseSelection\ApiResource;
use Lahatre\ResponseSelection\ResourceDefinition;
use Lahatre\Sale\Models\SaleLine;

/** The quantity is stored in the sale line's base unit and rendered in the unit it is sold in; `total_cost` is in minor units. */
class FulfillmentLineResource extends ApiResource
{
    protected static function define(ResourceDefinition $resource): void
    {
        $resource
            ->field('id')
            ->field('sale_line_id')
            ->field('stock_location_id')
            ->field('quantity', columns: ['quantity'], relations: ['saleLine'], computedBy: fn (Model $line): int => self::sold($line, 'quantity'))
            ->field('unit_code', relations: ['saleLine'], computedBy: fn (Model $line): string => self::saleLine($line)->display_unit_code)
            ->field('stock_ids')
            ->field('total_cost')
            ->field('lost_quantity', columns: ['lost_quantity'], relations: ['saleLine'], computedBy: fn (Model $line): int => self::sold($line, 'lost_quantity'))
            ->field('lost_cost')
            ->field('held_again_quantity', columns: ['held_again_quantity'], relations: ['saleLine'], computedBy: fn (Model $line): ?int => $line->getAttribute('held_again_quantity') === null ? null : self::sold($line, 'held_again_quantity'))
            ->field('created_at')
            ->field('updated_at');
    }

    private static function sold(Model $line, string $attribute): int
    {
        return (int) app(MasterInterface::class)->convertUnitFromBase((string) $line->getAttribute($attribute), self::saleLine($line)->display_unit_code)['amount'];
    }

    private static function saleLine(Model $line): SaleLine
    {
        /** @var SaleLine */
        return $line->getRelation('saleLine');
    }
}
