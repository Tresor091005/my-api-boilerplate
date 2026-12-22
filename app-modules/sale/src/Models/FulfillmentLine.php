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
 * @property int $lost_quantity left the stock but never reached the customer, in the sale line's base unit
 * @property int|null $lost_cost minor units: the share of `total_cost` lost
 * @property int|null $held_again_quantity what a `bill_and_hold` sale set aside again for the goods lost
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Fulfillment|null $fulfillment
 * @property-read SaleLine|null $saleLine
 *
 * @method static Builder<static>|FulfillmentLine newModelQuery()
 * @method static Builder<static>|FulfillmentLine newQuery()
 * @method static Builder<static>|FulfillmentLine query()
 * @method static FulfillmentLineFactory factory($count = null, $state = [])
 * @method static Builder<static>|FulfillmentLine whereCreatedAt($value)
 * @method static Builder<static>|FulfillmentLine whereFulfillmentId($value)
 * @method static Builder<static>|FulfillmentLine whereHeldAgainQuantity($value)
 * @method static Builder<static>|FulfillmentLine whereId($value)
 * @method static Builder<static>|FulfillmentLine whereLostCost($value)
 * @method static Builder<static>|FulfillmentLine whereLostQuantity($value)
 * @method static Builder<static>|FulfillmentLine whereOrganizationId($value)
 * @method static Builder<static>|FulfillmentLine whereQuantity($value)
 * @method static Builder<static>|FulfillmentLine whereSaleLineId($value)
 * @method static Builder<static>|FulfillmentLine whereStockIds($value)
 * @method static Builder<static>|FulfillmentLine whereStockLocationId($value)
 * @method static Builder<static>|FulfillmentLine whereTotalCost($value)
 * @method static Builder<static>|FulfillmentLine whereUpdatedAt($value)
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
        'lost_quantity',
        'lost_cost',
        'held_again_quantity',
    ];

    protected $casts = [
        'id'                  => 'string',
        'organization_id'     => 'string',
        'fulfillment_id'      => 'string',
        'sale_line_id'        => 'string',
        'stock_location_id'   => 'string',
        'quantity'            => 'integer',
        'stock_ids'           => 'array',
        'total_cost'          => 'integer',
        'lost_quantity'       => 'integer',
        'lost_cost'           => 'integer',
        'held_again_quantity' => 'integer',
        'created_at'          => 'immutable_datetime',
        'updated_at'          => 'immutable_datetime',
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
