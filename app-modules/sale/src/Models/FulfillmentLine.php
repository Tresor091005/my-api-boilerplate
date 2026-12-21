<?php

declare(strict_types=1);

namespace Lahatre\Sale\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Lahatre\Sale\Database\Factories\FulfillmentLineFactory;
use Lahatre\Shared\Traits\SharedTraits;

/**
 * What one sale line hands over from one warehouse; no warehouse for an item
 * that tracks no stock.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $fulfillment_id
 * @property string $sale_line_id
 * @property string|null $stock_location_id
 * @property int $quantity in the sale line's base unit
 * @property list<string>|null $stock_ids
 * @property int|null $total_cost minor units of the functional currency, once completed
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Fulfillment|null $fulfillment
 * @property-read SaleLine|null $saleLine
 *
 * @method static Builder<static>|FulfillmentLine newModelQuery()
 * @method static Builder<static>|FulfillmentLine newQuery()
 * @method static Builder<static>|FulfillmentLine query()
 * @method static FulfillmentLineFactory factory($count = null, $state = [])
 *
 * @mixin \Eloquent
 */
class FulfillmentLine extends Model
{
    use SharedTraits;

    protected $table = 'sale_fulfillment_lines';

    protected $fillable = [
        'organization_id',
        'fulfillment_id',
        'sale_line_id',
        'stock_location_id',
        'quantity',
        'stock_ids',
        'total_cost',
    ];

    protected $casts = [
        'id'                => 'string',
        'organization_id'   => 'string',
        'fulfillment_id'    => 'string',
        'sale_line_id'      => 'string',
        'stock_location_id' => 'string',
        'quantity'          => 'integer',
        'stock_ids'         => 'array',
        'total_cost'        => 'integer',
        'created_at'        => 'immutable_datetime',
        'updated_at'        => 'immutable_datetime',
    ];

    /** @return BelongsTo<Fulfillment, $this> */
    public function fulfillment(): BelongsTo
    {
        return $this->belongsTo(Fulfillment::class)
            ->where('sale_fulfillments.organization_id', currentOrganizationId());
    }

    /** @return BelongsTo<SaleLine, $this> */
    public function saleLine(): BelongsTo
    {
        return $this->belongsTo(SaleLine::class)
            ->where('sale_lines.organization_id', currentOrganizationId());
    }
}
