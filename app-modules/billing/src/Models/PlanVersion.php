<?php

declare(strict_types=1);

namespace Lahatre\Billing\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Lahatre\Billing\Database\Factories\PlanVersionFactory;
use Lahatre\Billing\Enums\PlanVersionStatus;
use Lahatre\Shared\Traits\SharedTraits;

/**
 * @property string $id
 * @property string $plan_id
 * @property int $version
 * @property PlanVersionStatus $status
 * @property int $price
 * @property string $currency_code
 * @property int $billing_interval_months
 * @property CarbonImmutable|null $published_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property CarbonImmutable|null $deleted_at
 * @property-read Plan $plan
 * @property-read Collection<int, PlanVersionFeature> $features
 * @property-read int|null $features_count
 * @property-read Collection<int, Subscription> $subscriptions
 * @property-read int|null $subscriptions_count
 *
 * @method static PlanVersionFactory factory($count = null, $state = [])
 * @method static Builder<static>|PlanVersion newModelQuery()
 * @method static Builder<static>|PlanVersion newQuery()
 * @method static Builder<static>|PlanVersion onlyTrashed()
 * @method static Builder<static>|PlanVersion query()
 * @method static Builder<static>|PlanVersion whereBillingIntervalMonths($value)
 * @method static Builder<static>|PlanVersion whereCreatedAt($value)
 * @method static Builder<static>|PlanVersion whereCurrencyCode($value)
 * @method static Builder<static>|PlanVersion whereDeletedAt($value)
 * @method static Builder<static>|PlanVersion whereId($value)
 * @method static Builder<static>|PlanVersion wherePlanId($value)
 * @method static Builder<static>|PlanVersion wherePrice($value)
 * @method static Builder<static>|PlanVersion wherePublishedAt($value)
 * @method static Builder<static>|PlanVersion whereStatus($value)
 * @method static Builder<static>|PlanVersion whereUpdatedAt($value)
 * @method static Builder<static>|PlanVersion whereVersion($value)
 * @method static Builder<static>|PlanVersion withTrashed(bool $withTrashed = true)
 * @method static Builder<static>|PlanVersion withoutTrashed()
 *
 * @mixin \Eloquent
 */
class PlanVersion extends Model
{
    use SharedTraits;
    use SoftDeletes;

    protected $table = 'billing_plan_versions';

    protected $fillable = [
        'plan_id',
        'version',
        'status',
        'price',
        'currency_code',
        'billing_interval_months',
        'published_at',
    ];

    protected $casts = [
        'id'                      => 'string',
        'plan_id'                 => 'string',
        'version'                 => 'integer',
        'status'                  => PlanVersionStatus::class,
        'price'                   => 'integer',
        'currency_code'           => 'string',
        'billing_interval_months' => 'integer',
        'published_at'            => 'immutable_datetime',
        'created_at'              => 'immutable_datetime',
        'updated_at'              => 'immutable_datetime',
        'deleted_at'              => 'immutable_datetime',
    ];

    /** @return BelongsTo<Plan, $this> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    /** @return HasMany<PlanVersionFeature, $this> */
    public function features(): HasMany
    {
        return $this->hasMany(PlanVersionFeature::class);
    }

    /** @return HasMany<Subscription, $this> */
    public function subscriptions(): HasMany
    {
        /** Callers must enforce organization authorization when using this cross-organization relation. */
        return $this->hasMany(Subscription::class);
    }
}
