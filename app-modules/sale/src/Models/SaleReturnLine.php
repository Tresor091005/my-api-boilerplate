<?php

declare(strict_types=1);

namespace Lahatre\Sale\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Lahatre\Sale\Database\Factories\SaleReturnLineFactory;
use Lahatre\Shared\Traits\SharedTraits;

/**
 * What comes back of one sale line to one warehouse; no warehouse for an item
 * that tracks no stock.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $return_id
 * @property string $sale_line_id
 * @property string|null $stock_location_id the warehouse the goods come back to
 * @property string|null $fulfillment_id the delivery they came from, when known
 * @property string|null $stock_id the lot they came from, when known
 * @property int $quantity in the sale line's base unit
 * @property int|null $total_cost minor units of the functional currency, once completed
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read SaleReturn|null $return
 * @property-read SaleLine|null $saleLine
 * @property-read Collection<int, SaleReturnLineOrigin> $origins
 *
 * @method static Builder<static>|SaleReturnLine newModelQuery()
 * @method static Builder<static>|SaleReturnLine newQuery()
 * @method static Builder<static>|SaleReturnLine query()
 * @method static SaleReturnLineFactory factory($count = null, $state = [])
 * @method static Builder<static>|SaleReturnLine whereCreatedAt($value)
 * @method static Builder<static>|SaleReturnLine whereFulfillmentId($value)
 * @method static Builder<static>|SaleReturnLine whereId($value)
 * @method static Builder<static>|SaleReturnLine whereOrganizationId($value)
 * @method static Builder<static>|SaleReturnLine whereQuantity($value)
 * @method static Builder<static>|SaleReturnLine whereReturnId($value)
 * @method static Builder<static>|SaleReturnLine whereSaleLineId($value)
 * @method static Builder<static>|SaleReturnLine whereStockId($value)
 * @method static Builder<static>|SaleReturnLine whereStockLocationId($value)
 * @method static Builder<static>|SaleReturnLine whereTotalCost($value)
 * @method static Builder<static>|SaleReturnLine whereUpdatedAt($value)
 *
 * @mixin \Eloquent
 */
class SaleReturnLine extends Model
{
    use SharedTraits;

    protected $table = 'sale_return_lines';

    protected $fillable = [
        'organization_id',
        'return_id',
        'sale_line_id',
        'stock_location_id',
        'fulfillment_id',
        'stock_id',
        'quantity',
        'total_cost',
    ];

    protected $casts = [
        'id'                => 'string',
        'organization_id'   => 'string',
        'return_id'         => 'string',
        'sale_line_id'      => 'string',
        'stock_location_id' => 'string',
        'fulfillment_id'    => 'string',
        'stock_id'          => 'string',
        'quantity'          => 'integer',
        'total_cost'        => 'integer',
        'created_at'        => 'immutable_datetime',
        'updated_at'        => 'immutable_datetime',
    ];

    /** @return BelongsTo<SaleReturn, $this> */
    public function return(): BelongsTo
    {
        return $this->belongsTo(SaleReturn::class, 'return_id')
            ->where('sale_returns.organization_id', currentOrganizationId());
    }

    /** @return BelongsTo<SaleLine, $this> */
    public function saleLine(): BelongsTo
    {
        return $this->belongsTo(SaleLine::class)
            ->where('sale_lines.organization_id', currentOrganizationId());
    }

    /** @return HasMany<SaleReturnLineOrigin, $this> */
    public function origins(): HasMany
    {
        return $this->hasMany(SaleReturnLineOrigin::class, 'return_line_id')
            ->where('sale_return_line_origins.organization_id', currentOrganizationId())
            ->orderBy('created_at')
            ->orderBy('id');
    }
}
