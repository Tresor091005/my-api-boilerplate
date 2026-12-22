<?php

declare(strict_types=1);

namespace Lahatre\Iam\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\SoftDeletes;
use Lahatre\Iam\Database\Factories\RoleFactory;
use Lahatre\Sentinel\Models\Role as SentinelRole;
use Lahatre\Shared\Traits\SharedTraits;

/**
 * @property string $id
 * @property string|null $team_id
 * @property string $name
 * @property string $scope
 * @property bool $is_active
 * @property string|null $description
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property CarbonImmutable|null $deleted_at
 * @property-read Collection<int, Permission> $permissions
 * @property-read int|null $permissions_count
 *
 * @method static Builder<static>|Role newModelQuery()
 * @method static Builder<static>|Role newQuery()
 * @method static Builder<static>|Role query()
 * @method static Builder<static>|Role whereCreatedAt($value)
 * @method static Builder<static>|Role whereDescription($value)
 * @method static Builder<static>|Role whereId($value)
 * @method static Builder<static>|Role whereName($value)
 * @method static Builder<static>|Role whereTeamId($value)
 * @method static Builder<static>|Role whereUpdatedAt($value)
 * @method static RoleFactory factory($count = null, $state = [])
 * @method static Builder<static>|Role onlyTrashed()
 * @method static Builder<static>|Role usableIn(string $organizationId)
 * @method static Builder<static>|Role whereDeletedAt($value)
 * @method static Builder<static>|Role whereIsActive($value)
 * @method static Builder<static>|Role whereScope($value)
 * @method static Builder<static>|Role withTrashed(bool $withTrashed = true)
 * @method static Builder<static>|Role withoutTrashed()
 *
 * @mixin \Eloquent
 */
class Role extends SentinelRole
{
    use SharedTraits;
    use SoftDeletes;

    protected $table = 'iam_roles';

    protected $fillable = [
        'team_id',
        'name',
        'is_active',
        'description',
    ];

    protected $attributes = [
        'is_active' => true,
    ];

    protected $casts = [
        'id'          => 'string',
        'team_id'     => 'string',
        'name'        => 'string',
        'scope'       => 'string',
        'is_active'   => 'boolean',
        'description' => 'string',
        'created_at'  => 'immutable_datetime',
        'updated_at'  => 'immutable_datetime',
        'deleted_at'  => 'immutable_datetime',
    ];

    /**
     * A built-in role is a global one: it has no organization and is shared by all of them.
     */
    public function isBuiltin(): bool
    {
        return $this->team_id === null;
    }

    /**
     * Whether an assignment in the organization may use this role: one of the organization's own
     * roles, or a built-in role.
     */
    public function isUsableIn(string $organizationId): bool
    {
        return $this->team_id === $organizationId || $this->isBuiltin();
    }

    /**
     * The roles usable in the organization: the query form of isUsableIn().
     *
     * @param  Builder<Role>  $query
     */
    public function scopeUsableIn(Builder $query, string $organizationId): void
    {
        $query->where(function (Builder $query) use ($organizationId): void {
            $query->where($query->qualifyColumn('team_id'), $organizationId)
                ->orWhereNull($query->qualifyColumn('team_id'));
        });
    }
}
