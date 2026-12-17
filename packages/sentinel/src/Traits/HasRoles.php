<?php

declare(strict_types=1);

namespace Lahatre\Sentinel\Traits;

use BackedEnum;
use Carbon\CarbonInterface;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\Date;
use Lahatre\Sentinel\AssignmentWriter;
use Lahatre\Sentinel\Context;
use Lahatre\Sentinel\Exceptions\UnknownPermission;
use Lahatre\Sentinel\Models\Permission;
use Lahatre\Sentinel\Models\Role;
use Lahatre\Sentinel\PermissionMemo;
use Lahatre\Sentinel\PermissionQuery;
use Lahatre\Sentinel\Settings;
use Lahatre\Sentinel\ValueResolver;

/**
 * Roles and permissions of a subject, checked in the current scope and team.
 *
 * @mixin Model
 */
trait HasRoles
{
    use DefersWritesUntilSaved;

    public static function bootHasRoles(): void
    {
        static::deleted(function (self $model): void {
            if (in_array(SoftDeletes::class, class_uses_recursive($model), true) && method_exists($model, 'isForceDeleting') && !$model->isForceDeleting()) {
                return;
            }

            foreach (['model_has_roles', 'model_has_permissions'] as $table) {
                PermissionQuery::table($table)
                    ->where('model_type', $model->getMorphClass())
                    ->where('model_id', $model->getKey())
                    ->delete();
            }

            app(PermissionMemo::class)->flush();
        });
    }

    /** Every assignment in the current team, inactive roles and ended ones included. */
    public function roles(): MorphToMany
    {
        return $this->sentinelRelation(Settings::roleModel(), 'model_has_roles', 'role_id');
    }

    /** Every direct permission in the current team, ended ones included. */
    public function permissions(): MorphToMany
    {
        return $this->sentinelRelation(Settings::permissionModel(), 'model_has_permissions', 'permission_id');
    }

    public function hasPermission(string|BackedEnum $permission): bool
    {
        return $this->sentinelGrants(ValueResolver::name($permission));
    }

    public function hasAnyPermission(string|BackedEnum|array ...$permissions): bool
    {
        foreach (ValueResolver::flatten($permissions) as $permission) {
            if ($this->sentinelGrants(ValueResolver::name($permission))) {
                return true;
            }
        }

        return false;
    }

    public function hasAllPermissions(string|BackedEnum|array ...$permissions): bool
    {
        foreach (ValueResolver::flatten($permissions) as $permission) {
            if (!$this->sentinelGrants(ValueResolver::name($permission))) {
                return false;
            }
        }

        return true;
    }

    /** @return list<string> */
    public function permissionNames(): array
    {
        return array_values(array_unique([...$this->directPermissionNames(), ...$this->permissionNamesViaRoles()]));
    }

    /** @return list<string> */
    public function directPermissionNames(): array
    {
        return $this->sentinelNamesInForce($this->sentinelPermissionSets()[PermissionQuery::VIA_DIRECT]);
    }

    /** @return list<string> */
    public function permissionNamesViaRoles(): array
    {
        return $this->sentinelNamesInForce($this->sentinelPermissionSets()[PermissionQuery::VIA_ROLES]);
    }

    public function hasRole(string|int|BackedEnum|Role $role): bool
    {
        $now = Date::now();

        foreach ($this->sentinelRoleRows() as $row) {
            if (PermissionQuery::inForceAt($row['expires_at'], $now) && self::sentinelRoleMatches($row, $role)) {
                return true;
            }
        }

        return false;
    }

    public function hasAnyRole(string|int|BackedEnum|Role|array ...$roles): bool
    {
        foreach (ValueResolver::flatten($roles) as $role) {
            if ($this->hasRole($role)) {
                return true;
            }
        }

        return false;
    }

    public function hasAllRoles(string|int|BackedEnum|Role|array ...$roles): bool
    {
        foreach (ValueResolver::flatten($roles) as $role) {
            if (!$this->hasRole($role)) {
                return false;
            }
        }

        return true;
    }

    /** @return list<string> */
    public function roleNames(): array
    {
        $now = Date::now();
        $names = [];

        foreach ($this->sentinelRoleRows() as $row) {
            if (PermissionQuery::inForceAt($row['expires_at'], $now)) {
                $names[] = $row['name'];
            }
        }

        return array_values(array_unique($names));
    }

    /** Permanent; a map from role to date (null: permanent) gives each its own end date. Others stay. */
    public function assignRole(mixed ...$roles): static
    {
        $dates = self::sentinelDateMap($roles);

        if ($dates !== null) {
            return $this->sentinelWriteDated('roles', $dates, AssignmentWriter::GIVE);
        }

        return $this->sentinelWriteRoles($roles, AssignmentWriter::GIVE, null);
    }

    /** Null means permanent. */
    public function assignRoleUntil(?DateTimeInterface $expiresAt, mixed ...$roles): static
    {
        return $this->sentinelWriteRoles($roles, AssignmentWriter::GIVE, AssignmentWriter::expiry($expiresAt));
    }

    public function removeRole(mixed ...$roles): static
    {
        return $this->sentinelWriteRoles($roles, AssignmentWriter::REMOVE, null);
    }

    /** A list keeps the end dates of kept rows; a map from role to date (null: permanent) sets them all. */
    public function syncRoles(mixed ...$roles): static
    {
        $dates = self::sentinelDateMap($roles);

        if ($dates === null) {
            return $this->sentinelWriteRoles($roles, AssignmentWriter::SYNC, null);
        }

        return $this->sentinelWriteDated('roles', $dates, AssignmentWriter::SYNC_DATES);
    }

    /** Permanent; a map from permission to date (null: permanent) gives each its own end date. Others stay. */
    public function givePermission(mixed ...$permissions): static
    {
        $dates = self::sentinelDateMap($permissions);

        if ($dates !== null) {
            return $this->sentinelWriteDated('permissions', $dates, AssignmentWriter::GIVE);
        }

        return $this->sentinelWritePermissions($permissions, AssignmentWriter::GIVE, null);
    }

    /** Null means permanent. */
    public function givePermissionUntil(?DateTimeInterface $expiresAt, mixed ...$permissions): static
    {
        return $this->sentinelWritePermissions($permissions, AssignmentWriter::GIVE, AssignmentWriter::expiry($expiresAt));
    }

    public function revokePermission(mixed ...$permissions): static
    {
        return $this->sentinelWritePermissions($permissions, AssignmentWriter::REMOVE, null);
    }

    /** A list keeps the end dates of kept rows; a map from permission to date (null: permanent) sets them all. */
    public function syncPermissions(mixed ...$permissions): static
    {
        $dates = self::sentinelDateMap($permissions);

        if ($dates === null) {
            return $this->sentinelWritePermissions($permissions, AssignmentWriter::SYNC, null);
        }

        return $this->sentinelWriteDated('permissions', $dates, AssignmentWriter::SYNC_DATES);
    }

    /** @param Builder<static> $query */
    public function scopeWithRole(Builder $query, mixed ...$roles): void
    {
        $query->whereExists($this->sentinelRoleExists($query, $roles));
    }

    /** @param Builder<static> $query */
    public function scopeWithoutRole(Builder $query, mixed ...$roles): void
    {
        $query->whereNotExists($this->sentinelRoleExists($query, $roles));
    }

    /** @param Builder<static> $query */
    public function scopeWithPermission(Builder $query, mixed ...$permissions): void
    {
        [$direct, $viaRoles] = $this->sentinelPermissionExists($query, $permissions);
        $query->where(fn (Builder $query): Builder => $query->whereExists($direct)->orWhereExists($viaRoles));
    }

    /** @param Builder<static> $query */
    public function scopeWithoutPermission(Builder $query, mixed ...$permissions): void
    {
        [$direct, $viaRoles] = $this->sentinelPermissionExists($query, $permissions);
        $query->whereNotExists($direct)->whereNotExists($viaRoles);
    }

    private function sentinelGrants(string $permission): bool
    {
        $sets = $this->sentinelPermissionSets();
        $now = Date::now();

        foreach ([PermissionQuery::VIA_DIRECT, PermissionQuery::VIA_ROLES] as $via) {
            if (array_key_exists($permission, $sets[$via]) && PermissionQuery::inForceAt($sets[$via][$permission], $now)) {
                return true;
            }
        }

        if (!app()->isProduction()) {
            $scope = app(Context::class)->scope();
            $catalog = app(PermissionMemo::class)->remember('catalog', $scope, fn (): array => PermissionQuery::catalog($scope));

            if (!isset($catalog[$permission])) {
                throw new UnknownPermission($permission, $scope);
            }
        }

        return false;
    }

    /** @return array{direct: array<string, ?CarbonInterface>, roles: array<string, ?CarbonInterface>} */
    private function sentinelPermissionSets(): array
    {
        $context = app(Context::class);
        $team = $context->requiredTeam();
        $scope = $context->scope();

        if (!$this->exists) {
            return [PermissionQuery::VIA_DIRECT => [], PermissionQuery::VIA_ROLES => []];
        }

        return app(PermissionMemo::class)->remember(
            'subject-permissions',
            $this->sentinelMemoKey($scope, $team),
            fn (): array => PermissionQuery::subjectPermissions($this, $scope, $team),
        );
    }

    /** @return list<array{id: int|string, name: string, expires_at: ?CarbonInterface}> */
    private function sentinelRoleRows(): array
    {
        $context = app(Context::class);
        $team = $context->requiredTeam();
        $scope = $context->scope();

        if (!$this->exists) {
            return [];
        }

        return app(PermissionMemo::class)->remember(
            'subject-roles',
            $this->sentinelMemoKey($scope, $team),
            fn (): array => PermissionQuery::subjectRoles($this, $scope, $team),
        );
    }

    private function sentinelMemoKey(string $scope, int|string|null $team): string
    {
        return json_encode([$this->getMorphClass(), (string) $this->getKey(), $scope, $team === null ? null : (string) $team], JSON_THROW_ON_ERROR);
    }

    /**
     * @param  array<string, ?CarbonInterface>  $names
     * @return list<string>
     */
    private function sentinelNamesInForce(array $names): array
    {
        $now = Date::now();

        return array_values(array_map(
            strval(...),
            array_keys(array_filter($names, fn (?CarbonInterface $expiresAt): bool => PermissionQuery::inForceAt($expiresAt, $now))),
        ));
    }

    /** @param array{id: int|string, name: string, expires_at: ?CarbonInterface} $row */
    private static function sentinelRoleMatches(array $row, string|int|BackedEnum|Role $role): bool
    {
        return match (true) {
            $role instanceof Role => (string) $row['id'] === (string) $role->getKey(),
            is_int($role)         => (string) $row['id'] === (string) $role,
            default               => $row['name'] === ValueResolver::name($role)
                || (Settings::keyType() !== 'int' && (string) $row['id'] === $role),
        };
    }

    /**
     * The map form of a sync: one array whose values are all dates or null.
     *
     * @param  list<mixed>  $values
     * @return array<int|string, ?DateTimeInterface>|null
     */
    private static function sentinelDateMap(array $values): ?array
    {
        if (count($values) !== 1 || !is_array($values[0]) || $values[0] === []) {
            return null;
        }

        foreach ($values[0] as $date) {
            if ($date !== null && !$date instanceof DateTimeInterface) {
                return null;
            }
        }

        return $values[0];
    }

    /** @param list<mixed> $roles */
    private function sentinelWriteRoles(array $roles, string $mode, ?CarbonInterface $expiresAt): static
    {
        $context = app(Context::class);
        $team = $context->requiredTeam();
        $keys = ValueResolver::roles(ValueResolver::flatten($roles), $context->scope(), $team);

        return $this->sentinelWrite('model_has_roles', 'role_id', array_fill_keys($keys, $expiresAt), $mode, $team);
    }

    /** @param list<mixed> $permissions */
    private function sentinelWritePermissions(array $permissions, string $mode, ?CarbonInterface $expiresAt): static
    {
        $context = app(Context::class);
        $team = $context->requiredTeam();
        $keys = ValueResolver::permissions(ValueResolver::flatten($permissions), $context->scope());

        return $this->sentinelWrite('model_has_permissions', 'permission_id', array_fill_keys($keys, $expiresAt), $mode, $team);
    }

    /**
     * @param  'roles'|'permissions'  $kind
     * @param  array<int|string, ?DateTimeInterface>  $dates
     * @param  AssignmentWriter::GIVE|AssignmentWriter::SYNC_DATES  $mode
     */
    private function sentinelWriteDated(string $kind, array $dates, string $mode): static
    {
        $expiries = array_map(AssignmentWriter::expiry(...), $dates);
        $context = app(Context::class);
        $team = $context->requiredTeam();
        $values = array_map(fn (int|string $value): int|string => $value, array_keys($expiries));
        $byValue = [];

        if ($kind === 'roles') {
            ValueResolver::roles($values, $context->scope(), $team, byValue: $byValue);
        } else {
            ValueResolver::permissions($values, $context->scope(), byValue: $byValue);
        }

        $targets = [];

        foreach ($expiries as $value => $expiresAt) {
            $targets[$byValue[(string) $value]] = $expiresAt;
        }

        return $kind === 'roles'
            ? $this->sentinelWrite('model_has_roles', 'role_id', $targets, $mode, $team)
            : $this->sentinelWrite('model_has_permissions', 'permission_id', $targets, $mode, $team);
    }

    /**
     * @param  'model_has_roles'|'model_has_permissions'  $table
     * @param  array<int|string, ?CarbonInterface>  $targets
     */
    private function sentinelWrite(string $table, string $foreignKey, array $targets, string $mode, int|string|null $team): static
    {
        $this->writeWhenSaved(function () use ($table, $foreignKey, $targets, $mode, $team): void {
            $teams = Settings::teamsEnabled();
            $rowBase = ['model_type' => $this->getMorphClass(), 'model_id' => $this->getKey()]
                + ($teams ? [Settings::teamKey() => $team] : []);

            AssignmentWriter::write(
                fn (): QueryBuilder => PermissionQuery::table($table)
                    ->where('model_type', $this->getMorphClass())
                    ->where('model_id', $this->getKey())
                    ->when($teams, fn (QueryBuilder $query): QueryBuilder => $query->where(Settings::teamKey(), $team)),
                $foreignKey,
                $targets,
                $mode,
                $rowBase,
                withExpiry: true,
            );

            app(PermissionMemo::class)->flush();
        });

        return $this;
    }

    /** @param class-string<Role|Permission> $related */
    private function sentinelRelation(string $related, string $table, string $relatedPivotKey): MorphToMany
    {
        $relation = $this->morphToMany($related, 'model', Settings::table($table), 'model_id', $relatedPivotKey)
            ->withPivot('expires_at');

        if (Settings::teamsEnabled()) {
            $relation->withPivot(Settings::teamKey())->wherePivot(Settings::teamKey(), app(Context::class)->requiredTeam());
        }

        return $relation;
    }

    /**
     * @param  Builder<static>  $query
     * @param  list<mixed>  $roles
     */
    private function sentinelRoleExists(Builder $query, array $roles): QueryBuilder
    {
        $context = app(Context::class);
        $team = $context->requiredTeam();
        $keys = ValueResolver::roles(ValueResolver::flatten($roles), $context->scope(), $team, strict: !app()->isProduction());

        return PermissionQuery::assignedRoles($this->getMorphClass(), $keys, $context->scope(), $team)
            ->select('a.role_id')
            ->whereColumn('a.model_id', $query->getModel()->getQualifiedKeyName());
    }

    /**
     * @param  Builder<static>  $query
     * @param  list<mixed>  $permissions
     * @return array{0: QueryBuilder, 1: QueryBuilder}
     */
    private function sentinelPermissionExists(Builder $query, array $permissions): array
    {
        $context = app(Context::class);
        $team = $context->requiredTeam();
        $scope = $context->scope();
        $keys = ValueResolver::permissions(ValueResolver::flatten($permissions), $scope, strict: !app()->isProduction());
        $subjectKey = $query->getModel()->getQualifiedKeyName();

        return [
            PermissionQuery::directPermissions($this->getMorphClass(), $keys, $scope, $team)
                ->select('a.permission_id')
                ->whereColumn('a.model_id', $subjectKey),
            PermissionQuery::permissionsViaRoles($this->getMorphClass(), $keys, $scope, $team)
                ->select('a.role_id')
                ->whereColumn('a.model_id', $subjectKey),
        ];
    }
}
