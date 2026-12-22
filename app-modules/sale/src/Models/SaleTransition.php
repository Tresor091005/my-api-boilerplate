<?php

declare(strict_types=1);

namespace Lahatre\Sale\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Lahatre\Sale\Database\Factories\SaleTransitionFactory;
use Lahatre\Sale\Enums\SaleEvent;
use Lahatre\Sale\Enums\SaleStatus;
use Lahatre\Shared\Traits\SharedTraits;

/**
 * @property string $id
 * @property string $organization_id
 * @property string $sale_id
 * @property SaleEvent $event
 * @property SaleStatus|null $from_status
 * @property SaleStatus $to_status
 * @property string|null $created_by the member role that made the gesture
 * @property string|null $reason
 * @property CarbonImmutable|null $created_at
 *
 * @method static Builder<static>|SaleTransition newModelQuery()
 * @method static Builder<static>|SaleTransition newQuery()
 * @method static Builder<static>|SaleTransition query()
 * @method static SaleTransitionFactory factory($count = null, $state = [])
 * @method static Builder<static>|SaleTransition whereCreatedAt($value)
 * @method static Builder<static>|SaleTransition whereCreatedBy($value)
 * @method static Builder<static>|SaleTransition whereEvent($value)
 * @method static Builder<static>|SaleTransition whereFromStatus($value)
 * @method static Builder<static>|SaleTransition whereId($value)
 * @method static Builder<static>|SaleTransition whereOrganizationId($value)
 * @method static Builder<static>|SaleTransition whereReason($value)
 * @method static Builder<static>|SaleTransition whereSaleId($value)
 * @method static Builder<static>|SaleTransition whereToStatus($value)
 *
 * @mixin \Eloquent
 */
class SaleTransition extends Model
{
    use SharedTraits;

    public const UPDATED_AT = null;

    protected $table = 'sale_transitions';

    protected $fillable = [
        'organization_id',
        'sale_id',
        'event',
        'from_status',
        'to_status',
        'created_by',
        'reason',
    ];

    protected $casts = [
        'id'              => 'string',
        'organization_id' => 'string',
        'sale_id'         => 'string',
        'event'           => SaleEvent::class,
        'from_status'     => SaleStatus::class,
        'to_status'       => SaleStatus::class,
        'created_by'      => 'string',
        'reason'          => 'string',
        'created_at'      => 'immutable_datetime',
    ];
}
