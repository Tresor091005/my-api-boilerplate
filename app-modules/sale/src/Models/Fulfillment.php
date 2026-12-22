<?php

declare(strict_types=1);

namespace Lahatre\Sale\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Lahatre\Sale\Database\Factories\FulfillmentFactory;
use Lahatre\Sale\Enums\FulfillmentStatus;
use Lahatre\Shared\Traits\SharedTraits;

/**
 * Goods of a sale handed over together.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $sale_id
 * @property string $number
 * @property FulfillmentStatus $status
 * @property string|null $block_transaction_id
 * @property string|null $out_transaction_id
 * @property CarbonImmutable|null $ready_at
 * @property string|null $ready_by the member role that last made it ready
 * @property CarbonImmutable|null $completed_at
 * @property string|null $completed_by
 * @property CarbonImmutable|null $cancelled_at
 * @property string|null $cancelled_by
 * @property string|null $cancellation_reason
 * @property string|null $loss_reason
 * @property string|null $created_by
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Sale|null $sale
 * @property-read Collection<int, FulfillmentLine> $lines
 *
 * @method static Builder<static>|Fulfillment newModelQuery()
 * @method static Builder<static>|Fulfillment newQuery()
 * @method static Builder<static>|Fulfillment query()
 * @method static FulfillmentFactory factory($count = null, $state = [])
 * @method static Builder<static>|Fulfillment whereBlockTransactionId($value)
 * @method static Builder<static>|Fulfillment whereCancellationReason($value)
 * @method static Builder<static>|Fulfillment whereCancelledAt($value)
 * @method static Builder<static>|Fulfillment whereCancelledBy($value)
 * @method static Builder<static>|Fulfillment whereCompletedAt($value)
 * @method static Builder<static>|Fulfillment whereCompletedBy($value)
 * @method static Builder<static>|Fulfillment whereCreatedAt($value)
 * @method static Builder<static>|Fulfillment whereCreatedBy($value)
 * @method static Builder<static>|Fulfillment whereId($value)
 * @method static Builder<static>|Fulfillment whereLossReason($value)
 * @method static Builder<static>|Fulfillment whereNumber($value)
 * @method static Builder<static>|Fulfillment whereOrganizationId($value)
 * @method static Builder<static>|Fulfillment whereOutTransactionId($value)
 * @method static Builder<static>|Fulfillment whereReadyAt($value)
 * @method static Builder<static>|Fulfillment whereReadyBy($value)
 * @method static Builder<static>|Fulfillment whereSaleId($value)
 * @method static Builder<static>|Fulfillment whereStatus($value)
 * @method static Builder<static>|Fulfillment whereUpdatedAt($value)
 *
 * @mixin \Eloquent
 */
class Fulfillment extends Model
{
    use SharedTraits;

    protected $table = 'sale_fulfillments';

    protected $fillable = [
        'organization_id',
        'sale_id',
        'number',
        'status',
        'block_transaction_id',
        'out_transaction_id',
        'ready_at',
        'ready_by',
        'completed_at',
        'completed_by',
        'cancelled_at',
        'cancelled_by',
        'cancellation_reason',
        'loss_reason',
        'created_by',
    ];

    protected $casts = [
        'id'                   => 'string',
        'organization_id'      => 'string',
        'sale_id'              => 'string',
        'number'               => 'string',
        'status'               => FulfillmentStatus::class,
        'block_transaction_id' => 'string',
        'out_transaction_id'   => 'string',
        'ready_at'             => 'immutable_datetime',
        'ready_by'             => 'string',
        'completed_at'         => 'immutable_datetime',
        'completed_by'         => 'string',
        'cancelled_at'         => 'immutable_datetime',
        'cancelled_by'         => 'string',
        'cancellation_reason'  => 'string',
        'loss_reason'          => 'string',
        'created_by'           => 'string',
        'created_at'           => 'immutable_datetime',
        'updated_at'           => 'immutable_datetime',
    ];

    /** @return BelongsTo<Sale, $this> */
    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class)
            ->where('sale_sales.organization_id', currentOrganizationId());
    }

    /** @return HasMany<FulfillmentLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(FulfillmentLine::class)
            ->where('sale_fulfillment_lines.organization_id', currentOrganizationId())
            ->orderBy('created_at')
            ->orderBy('id');
    }
}
