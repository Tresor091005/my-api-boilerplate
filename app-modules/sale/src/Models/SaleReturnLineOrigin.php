<?php

declare(strict_types=1);

namespace Lahatre\Sale\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Lahatre\Inventory\Models\InventoryMovement;
use Lahatre\Sale\Database\Factories\SaleReturnLineOriginFactory;
use Lahatre\Shared\Traits\SharedTraits;

/**
 * What a return line took back of one delivery and one lot.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $return_line_id
 * @property string $fulfillment_line_id
 * @property string|null $out_movement_id the inventory movement that took the lot out; none when no stock moved
 * @property int $quantity in the sale line's base unit
 * @property int|null $total_cost minor units
 * @property array|null $cost_breakdown the piece of the movement's breakdown that came back
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read SaleReturnLine|null $returnLine
 * @property-read FulfillmentLine|null $fulfillmentLine
 * @property-read InventoryMovement|null $outMovement
 *
 * @method static Builder<static>|SaleReturnLineOrigin newModelQuery()
 * @method static Builder<static>|SaleReturnLineOrigin newQuery()
 * @method static Builder<static>|SaleReturnLineOrigin query()
 * @method static SaleReturnLineOriginFactory factory($count = null, $state = [])
 * @method static Builder<static>|SaleReturnLineOrigin whereCostBreakdown($value)
 * @method static Builder<static>|SaleReturnLineOrigin whereCreatedAt($value)
 * @method static Builder<static>|SaleReturnLineOrigin whereFulfillmentLineId($value)
 * @method static Builder<static>|SaleReturnLineOrigin whereId($value)
 * @method static Builder<static>|SaleReturnLineOrigin whereOrganizationId($value)
 * @method static Builder<static>|SaleReturnLineOrigin whereOutMovementId($value)
 * @method static Builder<static>|SaleReturnLineOrigin whereQuantity($value)
 * @method static Builder<static>|SaleReturnLineOrigin whereReturnLineId($value)
 * @method static Builder<static>|SaleReturnLineOrigin whereTotalCost($value)
 * @method static Builder<static>|SaleReturnLineOrigin whereUpdatedAt($value)
 *
 * @mixin \Eloquent
 */
class SaleReturnLineOrigin extends Model
{
    use SharedTraits;

    protected $table = 'sale_return_line_origins';

    protected $fillable = [
        'organization_id',
        'return_line_id',
        'fulfillment_line_id',
        'out_movement_id',
        'quantity',
        'total_cost',
        'cost_breakdown',
    ];

    protected $casts = [
        'id'                  => 'string',
        'organization_id'     => 'string',
        'return_line_id'      => 'string',
        'fulfillment_line_id' => 'string',
        'out_movement_id'     => 'string',
        'quantity'            => 'integer',
        'total_cost'          => 'integer',
        'cost_breakdown'      => 'array',
        'created_at'          => 'immutable_datetime',
        'updated_at'          => 'immutable_datetime',
    ];

    /** @return BelongsTo<SaleReturnLine, $this> */
    public function returnLine(): BelongsTo
    {
        return $this->belongsTo(SaleReturnLine::class)
            ->where('sale_return_lines.organization_id', currentOrganizationId());
    }

    /** @return BelongsTo<FulfillmentLine, $this> */
    public function fulfillmentLine(): BelongsTo
    {
        return $this->belongsTo(FulfillmentLine::class)
            ->where('sale_fulfillment_lines.organization_id', currentOrganizationId());
    }

    /** @return BelongsTo<InventoryMovement, $this> */
    public function outMovement(): BelongsTo
    {
        return $this->belongsTo(InventoryMovement::class)
            ->where('inventory_movements.organization_id', currentOrganizationId());
    }
}
