<?php

declare(strict_types=1);

namespace Lahatre\Billing\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Lahatre\Billing\Database\Factories\PlanVersionFeatureFactory;
use Lahatre\Billing\Enums\FeatureType;
use Lahatre\Shared\Traits\SharedTraits;

/**
 * @property string $id
 * @property string $plan_version_id
 * @property string $feature_key
 * @property FeatureType $feature_type
 * @property int|null $allowance
 * @property list<string>|null $values
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property CarbonImmutable|null $deleted_at
 * @property-read PlanVersion $planVersion
 *
 * @method static PlanVersionFeatureFactory factory($count = null, $state = [])
 * @method static Builder<static>|PlanVersionFeature newModelQuery()
 * @method static Builder<static>|PlanVersionFeature newQuery()
 * @method static Builder<static>|PlanVersionFeature onlyTrashed()
 * @method static Builder<static>|PlanVersionFeature query()
 * @method static Builder<static>|PlanVersionFeature whereAllowance($value)
 * @method static Builder<static>|PlanVersionFeature whereCreatedAt($value)
 * @method static Builder<static>|PlanVersionFeature whereDeletedAt($value)
 * @method static Builder<static>|PlanVersionFeature whereFeatureKey($value)
 * @method static Builder<static>|PlanVersionFeature whereFeatureType($value)
 * @method static Builder<static>|PlanVersionFeature whereId($value)
 * @method static Builder<static>|PlanVersionFeature wherePlanVersionId($value)
 * @method static Builder<static>|PlanVersionFeature whereUpdatedAt($value)
 * @method static Builder<static>|PlanVersionFeature whereValues($value)
 * @method static Builder<static>|PlanVersionFeature withTrashed(bool $withTrashed = true)
 * @method static Builder<static>|PlanVersionFeature withoutTrashed()
 *
 * @mixin \Eloquent
 */
class PlanVersionFeature extends Model
{
    use SharedTraits;
    use SoftDeletes;

    protected $table = 'billing_plan_version_features';

    protected $fillable = [
        'plan_version_id',
        'feature_key',
        'feature_type',
        'allowance',
        'values',
    ];

    protected $casts = [
        'id'              => 'string',
        'feature_key'     => 'string',
        'feature_type'    => FeatureType::class,
        'plan_version_id' => 'string',
        'allowance'       => 'integer',
        'values'          => 'array',
        'created_at'      => 'immutable_datetime',
        'updated_at'      => 'immutable_datetime',
        'deleted_at'      => 'immutable_datetime',
    ];

    /** @return BelongsTo<PlanVersion, $this> */
    public function planVersion(): BelongsTo
    {
        return $this->belongsTo(PlanVersion::class);
    }
}
