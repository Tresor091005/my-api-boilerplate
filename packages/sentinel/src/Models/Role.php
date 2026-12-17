<?php

declare(strict_types=1);

namespace Lahatre\Sentinel\Models;

use BackedEnum;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;
use Lahatre\Sentinel\AssignmentWriter;
use Lahatre\Sentinel\Exceptions\SentinelException;
use Lahatre\Sentinel\Exceptions\UnknownPermission;
use Lahatre\Sentinel\PermissionMemo;
use Lahatre\Sentinel\PermissionQuery;
use Lahatre\Sentinel\Settings;
use Lahatre\Sentinel\Traits\DefersWritesUntilSaved;
use Lahatre\Sentinel\Traits\UsesConfiguredKey;
use Lahatre\Sentinel\ValueResolver;

/**
 * A named set of permissions of one scope. With teams enabled it is owned by a team, or global when its
 * team key is null. Creating one never reads the context.
 *
 * @property int|string $id
 * @property string $name
 * @property string $scope
 * @property bool $is_active
 */
class Role extends Model
{
    use DefersWritesUntilSaved;
    use UsesConfiguredKey;

    protected $guarded = [];

    protected $attributes = ['is_active' => true];

    public function getTable(): string
    {
        return Settings::table('roles');
    }

    public function permissions(): BelongsToMany
    {
        return $this->belongsToMany(
            Settings::permissionModel(),
            Settings::table('role_has_permissions'),
            'role_id',
            'permission_id',
        );
    }

    public function isGlobal(): bool
    {
        return !Settings::teamsEnabled() || $this->getAttribute(Settings::teamKey()) === null;
    }

    /** Whether the role lists the permission, active or not: the subject side decides what it grants. */
    public function hasPermission(string|BackedEnum $permission): bool
    {
        $name = ValueResolver::name($permission);

        if (in_array($name, $this->permissionNames(), true)) {
            return true;
        }

        if (!app()->isProduction()) {
            $scope = (string) $this->scope;
            $catalog = app(PermissionMemo::class)->remember('catalog', $scope, fn (): array => PermissionQuery::catalog($scope));

            if (!isset($catalog[$name])) {
                throw new UnknownPermission($name, $scope);
            }
        }

        return false;
    }

    public function hasAnyPermission(string|BackedEnum|array ...$permissions): bool
    {
        foreach (ValueResolver::flatten($permissions) as $permission) {
            if ($this->hasPermission($permission)) {
                return true;
            }
        }

        return false;
    }

    public function hasAllPermissions(string|BackedEnum|array ...$permissions): bool
    {
        foreach (ValueResolver::flatten($permissions) as $permission) {
            if (!$this->hasPermission($permission)) {
                return false;
            }
        }

        return true;
    }

    /** @return list<string> */
    public function permissionNames(): array
    {
        if (!$this->exists) {
            return [];
        }

        $key = $this->getKey();

        return app(PermissionMemo::class)->remember('role-permissions', (string) $key, fn (): array => PermissionQuery::rolePermissions($key));
    }

    public function givePermission(mixed ...$permissions): static
    {
        return $this->writePermissions($permissions, AssignmentWriter::GIVE);
    }

    public function revokePermission(mixed ...$permissions): static
    {
        return $this->writePermissions($permissions, AssignmentWriter::REMOVE);
    }

    public function syncPermissions(mixed ...$permissions): static
    {
        return $this->writePermissions($permissions, AssignmentWriter::SYNC);
    }

    protected static function booted(): void
    {
        static::saving(function (Role $role): void {
            if (is_string($role->getAttribute('name'))) {
                $role->setAttribute('name', Str::squish($role->getAttribute('name')));
            }

            if (!$role->exists) {
                $role->checkTeamKeyGiven();

                if ($role->getAttribute('scope') === null) {
                    $role->setAttribute('scope', Settings::defaultScope());
                }
            }

            if (Settings::teamsEnabled() && $role->isDirty(['name', 'scope', Settings::teamKey()])) {
                $role->checkNameFreeAcrossTeams();
            }
        });

        $flush = function (): void {
            app(PermissionMemo::class)->flush();
        };

        static::saved($flush);
        static::deleted($flush);
    }

    private function checkTeamKeyGiven(): void
    {
        $given = array_key_exists(Settings::teamKey(), $this->getAttributes());

        if (Settings::teamsEnabled() && !$given) {
            throw SentinelException::roleTeamRequired();
        }

        if (!Settings::teamsEnabled() && $given) {
            throw SentinelException::teamsDisabled();
        }
    }

    /** A team role may not share its name with a global role of the same scope, and the reverse. */
    private function checkNameFreeAcrossTeams(): void
    {
        $teamKey = Settings::teamKey();
        $global = $this->getAttribute($teamKey) === null;

        $taken = PermissionQuery::notDeleted(PermissionQuery::table('roles'), 'roles')
            ->where('scope', $this->scope)
            ->where('name', $this->name)
            ->when($global, fn (Builder $query): Builder => $query->whereNotNull($teamKey), fn (Builder $query): Builder => $query->whereNull($teamKey))
            ->when($this->exists, fn (Builder $query): Builder => $query->where('id', '!=', $this->getKey()))
            ->exists();

        if ($taken) {
            throw SentinelException::roleNameTaken((string) $this->name, $global ? 'team' : 'global', (string) $this->scope);
        }
    }

    /** @param list<mixed> $permissions */
    private function writePermissions(array $permissions, string $mode): static
    {
        $keys = ValueResolver::permissions(ValueResolver::flatten($permissions), (string) ($this->scope ?? Settings::defaultScope()));

        $this->writeWhenSaved(function () use ($keys, $mode): void {
            AssignmentWriter::write(
                fn (): Builder => PermissionQuery::table('role_has_permissions')->where('role_id', $this->getKey()),
                'permission_id',
                array_fill_keys($keys, null),
                $mode,
                ['role_id' => $this->getKey()],
                withExpiry: false,
            );

            app(PermissionMemo::class)->flush();
        });

        return $this;
    }
}
