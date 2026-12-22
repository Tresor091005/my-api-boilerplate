<?php

declare(strict_types=1);

namespace Lahatre\Iam\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Lahatre\Iam\Database\Factories\PermissionFactory;
use Lahatre\Sentinel\Models\Permission as SentinelPermission;
use Lahatre\Shared\Traits\SharedTraits;

/**
 * @property string $id
 * @property string $name
 * @property string $scope
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Collection<int, Role> $roles
 * @property-read int|null $roles_count
 *
 * @method static Builder<static>|Permission newModelQuery()
 * @method static Builder<static>|Permission newQuery()
 * @method static Builder<static>|Permission query()
 * @method static Builder<static>|Permission whereCreatedAt($value)
 * @method static Builder<static>|Permission whereId($value)
 * @method static Builder<static>|Permission whereName($value)
 * @method static Builder<static>|Permission whereUpdatedAt($value)
 * @method static PermissionFactory factory($count = null, $state = [])
 * @method static Builder<static>|Permission whereScope($value)
 *
 * @mixin \Eloquent
 */
class Permission extends SentinelPermission
{
    use SharedTraits;

    protected $table = 'iam_permissions';

    protected $fillable = [
        'name',
    ];

    protected $casts = [
        'id'         => 'string',
        'name'       => 'string',
        'scope'      => 'string',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];
}
