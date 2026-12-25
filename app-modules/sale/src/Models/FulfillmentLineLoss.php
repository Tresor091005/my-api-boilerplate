<?php

declare(strict_types=1);

namespace Lahatre\Sale\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Lahatre\Sale\Database\Factories\FulfillmentLineLossFactory;
use Lahatre\Shared\Traits\SharedTraits;

/**
 * What a fulfillment line lost on the way of one lot it took.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $fulfillment_line_id
 * @property string $out_movement_id the inventory movement that took the lot out
 * @property int $quantity in the sale line's base unit
 * @property int $total_cost minor units: the exact share of the movement's cost
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read FulfillmentLine|null $fulfillmentLine
 *
 * @method static Builder<static>|FulfillmentLineLoss newModelQuery()
 * @method static Builder<static>|FulfillmentLineLoss newQuery()
 * @method static Builder<static>|FulfillmentLineLoss query()
 * @method static FulfillmentLineLossFactory factory($count = null, $state = [])
 * @method static Builder<static>|FulfillmentLineLoss whereCreatedAt($value)
 * @method static Builder<static>|FulfillmentLineLoss whereFulfillmentLineId($value)
 * @method static Builder<static>|FulfillmentLineLoss whereId($value)
 * @method static Builder<static>|FulfillmentLineLoss whereOrganizationId($value)
 * @method static Builder<static>|FulfillmentLineLoss whereOutMovementId($value)
 * @method static Builder<static>|FulfillmentLineLoss whereQuantity($value)
 * @method static Builder<static>|FulfillmentLineLoss whereTotalCost($value)
 * @method static Builder<static>|FulfillmentLineLoss whereUpdatedAt($value)
 *
 * @mixin \Eloquent
 */
class FulfillmentLineLoss extends Model
{
    use SharedTraits;

    protected $table = 'sale_fulfillment_line_losses';

    protected $fillable = [
        'organization_id',
        'fulfillment_line_id',
        'out_movement_id',
        'quantity',
        'total_cost',
    ];

    protected $casts = [
        'id'                  => 'string',
        'organization_id'     => 'string',
        'fulfillment_line_id' => 'string',
        'out_movement_id'     => 'string',
        'quantity'            => 'integer',
        'total_cost'          => 'integer',
        'created_at'          => 'immutable_datetime',
        'updated_at'          => 'immutable_datetime',
    ];

    /** @return BelongsTo<FulfillmentLine, $this> */
    public function fulfillmentLine(): BelongsTo
    {
        return $this->belongsTo(FulfillmentLine::class)
            ->where('sale_fulfillment_lines.organization_id', currentOrganizationId());
    }
}
