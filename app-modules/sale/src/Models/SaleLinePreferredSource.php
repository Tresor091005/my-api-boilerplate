<?php

declare(strict_types=1);

namespace Lahatre\Sale\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Lahatre\Sale\Database\Factories\SaleLinePreferredSourceFactory;
use Lahatre\Shared\Traits\SharedTraits;

/**
 * Where the seller wishes a `progress_billing` line to leave from; binds
 * nothing, a fulfillment decides.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $sale_line_id
 * @property string $stock_location_id
 * @property int $quantity in the line's base unit
 * @property list<string>|null $stock_ids
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read SaleLine|null $line
 *
 * @method static Builder<static>|SaleLinePreferredSource newModelQuery()
 * @method static Builder<static>|SaleLinePreferredSource newQuery()
 * @method static Builder<static>|SaleLinePreferredSource query()
 * @method static SaleLinePreferredSourceFactory factory($count = null, $state = [])
 * @method static Builder<static>|SaleLinePreferredSource whereCreatedAt($value)
 * @method static Builder<static>|SaleLinePreferredSource whereId($value)
 * @method static Builder<static>|SaleLinePreferredSource whereOrganizationId($value)
 * @method static Builder<static>|SaleLinePreferredSource whereQuantity($value)
 * @method static Builder<static>|SaleLinePreferredSource whereSaleLineId($value)
 * @method static Builder<static>|SaleLinePreferredSource whereStockIds($value)
 * @method static Builder<static>|SaleLinePreferredSource whereStockLocationId($value)
 * @method static Builder<static>|SaleLinePreferredSource whereUpdatedAt($value)
 *
 * @mixin \Eloquent
 */
class SaleLinePreferredSource extends Model
{
    use SharedTraits;

    protected $table = 'sale_line_preferred_sources';

    protected $fillable = [
        'organization_id',
        'sale_line_id',
        'stock_location_id',
        'quantity',
        'stock_ids',
    ];

    protected $casts = [
        'id'                => 'string',
        'organization_id'   => 'string',
        'sale_line_id'      => 'string',
        'stock_location_id' => 'string',
        'quantity'          => 'integer',
        'stock_ids'         => 'array',
        'created_at'        => 'immutable_datetime',
        'updated_at'        => 'immutable_datetime',
    ];

    /** @return BelongsTo<SaleLine, $this> */
    public function line(): BelongsTo
    {
        return $this->belongsTo(SaleLine::class, 'sale_line_id')
            ->where('sale_lines.organization_id', currentOrganizationId());
    }
}
