<?php

declare(strict_types=1);

namespace Lahatre\Billing\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Lahatre\Billing\Database\Factories\TrialFactory;
use Lahatre\Shared\Traits\SharedTraits;

/**
 * @property string $id
 * @property string $organization_id
 * @property string $plan_version_id
 * @property CarbonImmutable $starts_at
 * @property CarbonImmutable $ends_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read PlanVersion $planVersion
 *
 * @method static TrialFactory factory($count = null, $state = [])
 * @method static Builder<static>|Trial newModelQuery()
 * @method static Builder<static>|Trial newQuery()
 * @method static Builder<static>|Trial query()
 * @method static Builder<static>|Trial whereCreatedAt($value)
 * @method static Builder<static>|Trial whereEndsAt($value)
 * @method static Builder<static>|Trial whereId($value)
 * @method static Builder<static>|Trial whereOrganizationId($value)
 * @method static Builder<static>|Trial wherePlanVersionId($value)
 * @method static Builder<static>|Trial whereStartsAt($value)
 * @method static Builder<static>|Trial whereUpdatedAt($value)
 *
 * @mixin \Eloquent
 */
class Trial extends Model
{
    use SharedTraits;

    protected $table = 'billing_trials';

    protected $fillable = [
        'organization_id',
        'plan_version_id',
        'starts_at',
        'ends_at',
    ];

    protected $casts = [
        'id'              => 'string',
        'organization_id' => 'string',
        'plan_version_id' => 'string',
        'starts_at'       => 'immutable_datetime',
        'ends_at'         => 'immutable_datetime',
        'created_at'      => 'immutable_datetime',
        'updated_at'      => 'immutable_datetime',
    ];

    /** @return BelongsTo<PlanVersion, $this> */
    public function planVersion(): BelongsTo
    {
        return $this->belongsTo(PlanVersion::class);
    }
}
