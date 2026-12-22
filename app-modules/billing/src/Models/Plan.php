<?php

declare(strict_types=1);

namespace Lahatre\Billing\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Lahatre\Billing\Database\Factories\PlanFactory;
use Lahatre\Billing\Enums\PlanStatus;
use Lahatre\Billing\Enums\PlanVersionStatus;
use Lahatre\Shared\Traits\SharedTraits;

/**
 * @property string $id
 * @property string $code
 * @property string $name
 * @property bool $is_trial
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property CarbonImmutable|null $deleted_at
 * @property-read PlanVersion|null $currentVersion
 * @property-read PlanVersion|null $draftVersion
 * @property-read Collection<int, PlanVersion> $versions
 * @property-read int|null $versions_count
 *
 * @method static PlanFactory factory($count = null, $state = [])
 * @method static Builder<static>|Plan newModelQuery()
 * @method static Builder<static>|Plan newQuery()
 * @method static Builder<static>|Plan onlyTrashed()
 * @method static Builder<static>|Plan query()
 * @method static Builder<static>|Plan whereCode($value)
 * @method static Builder<static>|Plan whereCreatedAt($value)
 * @method static Builder<static>|Plan whereDeletedAt($value)
 * @method static Builder<static>|Plan whereId($value)
 * @method static Builder<static>|Plan whereIsTrial($value)
 * @method static Builder<static>|Plan whereName($value)
 * @method static Builder<static>|Plan whereStatus(PlanStatus $status)
 * @method static Builder<static>|Plan whereUpdatedAt($value)
 * @method static Builder<static>|Plan withStatus()
 * @method static Builder<static>|Plan withTrashed(bool $withTrashed = true)
 * @method static Builder<static>|Plan withoutTrashed()
 *
 * @mixin \Eloquent
 */
class Plan extends Model
{
    use SharedTraits;
    use SoftDeletes;

    protected $table = 'billing_plans';

    protected $fillable = [
        'name',
    ];

    protected $casts = [
        'id'         => 'string',
        'code'       => 'string',
        'name'       => 'string',
        'is_trial'   => 'boolean',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
        'deleted_at' => 'immutable_datetime',
    ];

    /** @return HasMany<PlanVersion, $this> */
    public function versions(): HasMany
    {
        return $this->hasMany(PlanVersion::class);
    }

    /** @return HasOne<PlanVersion, $this> */
    public function currentVersion(): HasOne
    {
        return $this->hasOne(PlanVersion::class)->where('status', PlanVersionStatus::Published);
    }

    /** @return HasOne<PlanVersion, $this> */
    public function draftVersion(): HasOne
    {
        return $this->hasOne(PlanVersion::class)->where('status', PlanVersionStatus::Draft);
    }

    /** Reload the plan with the aggregates its status is computed from. */
    public function freshWithStatus(): self
    {
        return self::query()->withStatus()->findOrFail($this->getKey());
    }

    /**
     * Add is_on_sale and has_been_subscribed, from which PlanStatus::of() derives the status.
     *
     * @param  Builder<Plan>  $query
     */
    public function scopeWithStatus(Builder $query): void
    {
        $query->withExists([
            'currentVersion as is_on_sale',
            'versions as has_been_subscribed' => $this->subscribedVersions(...),
        ]);
    }

    /** @param  Builder<Plan>  $query */
    public function scopeWhereStatus(Builder $query, PlanStatus $status): void
    {
        match ($status) {
            PlanStatus::OnSale  => $query->whereHas('currentVersion'),
            PlanStatus::Retired => $query->whereDoesntHave('currentVersion')
                ->whereHas('versions', fn (Builder $versions): Builder => $this->subscribedVersions($versions)),
            PlanStatus::Unused => $query->whereDoesntHave('currentVersion')
                ->whereDoesntHave('versions', fn (Builder $versions): Builder => $this->subscribedVersions($versions)),
        };
    }

    /**
     * Versions an organization subscribed to at least once, deleted versions and subscriptions included.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $versions
     * @return Builder<TModel>
     */
    private function subscribedVersions(Builder $versions): Builder
    {
        return $versions->withoutGlobalScope(SoftDeletingScope::class)->whereHas(
            'subscriptions',
            fn (Builder $subscriptions): Builder => $subscriptions->withoutGlobalScope(SoftDeletingScope::class),
        );
    }
}
