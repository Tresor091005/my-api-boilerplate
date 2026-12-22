<?php

declare(strict_types=1);

namespace Lahatre\Sale\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Lahatre\Sale\Database\Factories\SaleLineSourceFactory;
use Lahatre\Shared\Traits\SharedTraits;

/**
 * A warehouse a line's goods leave from: committed by the seller (`counter`,
 * `bill_and_hold`) or written as goods leave (`progress_billing`).
 *
 * @property string $id
 * @property string $organization_id
 * @property string $sale_line_id
 * @property string $stock_location_id
 * @property int $quantity in the line's base unit
 * @property int $delivered_quantity in the line's base unit
 * @property list<string>|null $stock_ids
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read SaleLine|null $line
 *
 * @method static Builder<static>|SaleLineSource newModelQuery()
 * @method static Builder<static>|SaleLineSource newQuery()
 * @method static Builder<static>|SaleLineSource query()
 * @method static SaleLineSourceFactory factory($count = null, $state = [])
 * @method static Builder<static>|SaleLineSource whereCreatedAt($value)
 * @method static Builder<static>|SaleLineSource whereDeliveredQuantity($value)
 * @method static Builder<static>|SaleLineSource whereId($value)
 * @method static Builder<static>|SaleLineSource whereOrganizationId($value)
 * @method static Builder<static>|SaleLineSource whereQuantity($value)
 * @method static Builder<static>|SaleLineSource whereSaleLineId($value)
 * @method static Builder<static>|SaleLineSource whereStockIds($value)
 * @method static Builder<static>|SaleLineSource whereStockLocationId($value)
 * @method static Builder<static>|SaleLineSource whereUpdatedAt($value)
 *
 * @mixin \Eloquent
 */
class SaleLineSource extends Model
{
    use SharedTraits;

    protected $table = 'sale_line_sources';

    protected $fillable = [
        'organization_id',
        'sale_line_id',
        'stock_location_id',
        'quantity',
        'delivered_quantity',
        'stock_ids',
    ];

    protected $casts = [
        'id'                 => 'string',
        'organization_id'    => 'string',
        'sale_line_id'       => 'string',
        'stock_location_id'  => 'string',
        'quantity'           => 'integer',
        'delivered_quantity' => 'integer',
        'stock_ids'          => 'array',
        'created_at'         => 'immutable_datetime',
        'updated_at'         => 'immutable_datetime',
    ];

    /** @return BelongsTo<SaleLine, $this> */
    public function line(): BelongsTo
    {
        return $this->belongsTo(SaleLine::class, 'sale_line_id')
            ->where('sale_lines.organization_id', currentOrganizationId());
    }
}
