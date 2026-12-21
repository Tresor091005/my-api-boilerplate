<?php

declare(strict_types=1);

namespace Lahatre\Sale\Http\Resources;

use Illuminate\Database\Eloquent\Model;
use Lahatre\Master\Contracts\MasterInterface;
use Lahatre\ResponseSelection\ApiResource;
use Lahatre\ResponseSelection\ResourceDefinition;
use Lahatre\Sale\Models\SaleLine;

/** A wish only. Quantities are stored in the line's base unit and rendered in the unit it is sold in. */
class SaleLinePreferredSourceResource extends ApiResource
{
    protected static function define(ResourceDefinition $resource): void
    {
        $resource
            ->field('id')
            ->field('stock_location_id')
            ->field('quantity', columns: ['quantity'], relations: ['line'], computedBy: fn (Model $source): int => self::sold($source, 'quantity'))
            ->field('stock_ids')
            ->field('created_at')
            ->field('updated_at');
    }

    private static function sold(Model $source, string $column): int
    {
        /** @var SaleLine $line */
        $line = $source->getRelation('line');

        return (int) app(MasterInterface::class)->convertUnitFromBase((string) $source->getAttribute($column), $line->display_unit_code)['amount'];
    }
}
