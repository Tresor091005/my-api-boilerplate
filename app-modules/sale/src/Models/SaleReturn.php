<?php

declare(strict_types=1);

namespace Lahatre\Sale\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Lahatre\Sale\Database\Factories\SaleReturnFactory;
use Lahatre\Sale\Enums\SaleReturnStatus;
use Lahatre\Shared\Traits\SharedTraits;

/**
 * Goods of a sale that came back together after they were delivered right.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $sale_id
 * @property string $number
 * @property SaleReturnStatus $status
 * @property string $reason
 * @property string|null $in_transaction_id
 * @property CarbonImmutable|null $completed_at
 * @property string|null $completed_by
 * @property CarbonImmutable|null $cancelled_at
 * @property string|null $cancelled_by
 * @property string|null $cancellation_reason
 * @property string|null $created_by
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Sale|null $sale
 * @property-read Collection<int, SaleReturnLine> $lines
 *
 * @method static Builder<static>|SaleReturn newModelQuery()
 * @method static Builder<static>|SaleReturn newQuery()
 * @method static Builder<static>|SaleReturn query()
 * @method static SaleReturnFactory factory($count = null, $state = [])
 * @method static Builder<static>|SaleReturn whereCancellationReason($value)
 * @method static Builder<static>|SaleReturn whereCancelledAt($value)
 * @method static Builder<static>|SaleReturn whereCancelledBy($value)
 * @method static Builder<static>|SaleReturn whereCompletedAt($value)
 * @method static Builder<static>|SaleReturn whereCompletedBy($value)
 * @method static Builder<static>|SaleReturn whereCreatedAt($value)
 * @method static Builder<static>|SaleReturn whereCreatedBy($value)
 * @method static Builder<static>|SaleReturn whereId($value)
 * @method static Builder<static>|SaleReturn whereInTransactionId($value)
 * @method static Builder<static>|SaleReturn whereNumber($value)
 * @method static Builder<static>|SaleReturn whereOrganizationId($value)
 * @method static Builder<static>|SaleReturn whereReason($value)
 * @method static Builder<static>|SaleReturn whereSaleId($value)
 * @method static Builder<static>|SaleReturn whereStatus($value)
 * @method static Builder<static>|SaleReturn whereUpdatedAt($value)
 *
 * @mixin \Eloquent
 */
class SaleReturn extends Model
{
    use SharedTraits;

    protected $table = 'sale_returns';

    protected $fillable = [
        'organization_id',
        'sale_id',
        'number',
        'status',
        'reason',
        'in_transaction_id',
        'completed_at',
        'completed_by',
        'cancelled_at',
        'cancelled_by',
        'cancellation_reason',
        'created_by',
    ];

    protected $casts = [
        'id'                  => 'string',
        'organization_id'     => 'string',
        'sale_id'             => 'string',
        'number'              => 'string',
        'status'              => SaleReturnStatus::class,
        'reason'              => 'string',
        'in_transaction_id'   => 'string',
        'completed_at'        => 'immutable_datetime',
        'completed_by'        => 'string',
        'cancelled_at'        => 'immutable_datetime',
        'cancelled_by'        => 'string',
        'cancellation_reason' => 'string',
        'created_by'          => 'string',
        'created_at'          => 'immutable_datetime',
        'updated_at'          => 'immutable_datetime',
    ];

    /** @return BelongsTo<Sale, $this> */
    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class)
            ->where('sale_sales.organization_id', currentOrganizationId());
    }

    /** @return HasMany<SaleReturnLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(SaleReturnLine::class, 'return_id')
            ->where('sale_return_lines.organization_id', currentOrganizationId())
            ->orderBy('created_at')
            ->orderBy('id');
    }
}
