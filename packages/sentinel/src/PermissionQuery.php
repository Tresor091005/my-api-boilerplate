<?php

declare(strict_types=1);

namespace Lahatre\Sentinel;

use Carbon\CarbonInterface;
use DateTimeInterface;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Date;

/**
 * The read queries of the package. Expiry is always compared with Laravel's now(), bound as a parameter.
 */
final class PermissionQuery
{
    public const string VIA_DIRECT = 'direct';

    public const string VIA_ROLES = 'roles';

    /** @param 'roles'|'permissions'|'role_has_permissions'|'model_has_roles'|'model_has_permissions' $table */
    public static function table(string $table, ?string $alias = null): Builder
    {
        $name = Settings::table($table);

        return self::connection()->table($alias === null ? $name : "{$name} as {$alias}");
    }

    /**
     * Permission names of a subject, by path, with the latest end date among the rows giving each name.
     *
     * @return array{direct: array<string, ?CarbonInterface>, roles: array<string, ?CarbonInterface>}
     */
    public static function subjectPermissions(Model $subject, string $scope, int|string|null $team): array
    {
        $direct = self::directPermissions($subject->getMorphClass(), null, $scope, $team)
            ->select(['p.name', 'a.expires_at'])
            ->selectRaw("'".self::VIA_DIRECT."' as via")
            ->where('a.model_id', $subject->getKey());

        $viaRoles = self::permissionsViaRoles($subject->getMorphClass(), null, $scope, $team)
            ->select(['p.name', 'a.expires_at'])
            ->selectRaw("'".self::VIA_ROLES."' as via")
            ->where('a.model_id', $subject->getKey());

        $names = [self::VIA_DIRECT => [], self::VIA_ROLES => []];

        foreach ($direct->unionAll($viaRoles)->get() as $row) {
            $name = (string) $row->name;
            $expiresAt = self::date($row->expires_at);
            $known = array_key_exists($name, $names[$row->via]);
            $names[$row->via][$name] = $known ? self::later($names[$row->via][$name], $expiresAt) : $expiresAt;
        }

        return $names;
    }

    /**
     * Active roles of a subject whose assignment has not ended.
     *
     * @return list<array{id: int|string, name: string, expires_at: ?CarbonInterface}>
     */
    public static function subjectRoles(Model $subject, string $scope, int|string|null $team): array
    {
        return self::assignedRoles($subject->getMorphClass(), null, $scope, $team)
            ->select(['r.id', 'r.name', 'a.expires_at'])
            ->where('a.model_id', $subject->getKey())
            ->get()
            ->map(fn (object $row): array => [
                'id'         => $row->id,
                'name'       => (string) $row->name,
                'expires_at' => self::date($row->expires_at),
            ])
            ->values()
            ->all();
    }

    /** @return list<string> */
    public static function rolePermissions(int|string $roleKey): array
    {
        return self::table('role_has_permissions', 'rp')
            ->join(Settings::table('permissions').' as p', 'p.id', '=', 'rp.permission_id')
            ->where('rp.role_id', $roleKey)
            ->tap(fn (Builder $query): Builder => self::notDeleted($query, 'permissions', 'p'))
            ->pluck('p.name')
            ->map(fn (mixed $name): string => (string) $name)
            ->all();
    }

    /** @return array<string, true> */
    public static function catalog(string $scope): array
    {
        $names = self::notDeleted(self::table('permissions'), 'permissions')->where('scope', $scope)->pluck('name')->map(strval(...))->all();

        return array_fill_keys($names, true);
    }

    /**
     * Direct permission rows still in force, joined to `permissions as p`, from `model_has_permissions as a`.
     *
     * @param  list<int|string>|null  $permissionKeys  null: any permission
     */
    public static function directPermissions(string $morphClass, ?array $permissionKeys, string $scope, int|string|null $team): Builder
    {
        $query = self::table('model_has_permissions', 'a')
            ->join(Settings::table('permissions').' as p', 'p.id', '=', 'a.permission_id')
            ->where('a.model_type', $morphClass)
            ->where('p.scope', $scope)
            ->when($permissionKeys !== null, fn (Builder $query): Builder => $query->whereIn('p.id', $permissionKeys));

        return self::inForce(self::inTeam(self::notDeleted($query, 'permissions', 'p'), $team));
    }

    /**
     * Permission rows reached through active roles whose assignment is still in force, from
     * `model_has_roles as a`, `roles as r` and `permissions as p`.
     *
     * @param  list<int|string>|null  $permissionKeys  null: any permission
     */
    public static function permissionsViaRoles(string $morphClass, ?array $permissionKeys, string $scope, int|string|null $team): Builder
    {
        $query = self::assignedRoles($morphClass, null, $scope, $team)
            ->join(Settings::table('role_has_permissions').' as rp', 'rp.role_id', '=', 'r.id')
            ->join(Settings::table('permissions').' as p', 'p.id', '=', 'rp.permission_id')
            ->when($permissionKeys !== null, fn (Builder $query): Builder => $query->whereIn('p.id', $permissionKeys));

        return self::notDeleted($query, 'permissions', 'p');
    }

    /**
     * Assignments of active roles still in force, from `model_has_roles as a` joined to `roles as r`.
     *
     * @param  list<int|string>|null  $roleKeys  null: any role
     */
    public static function assignedRoles(string $morphClass, ?array $roleKeys, string $scope, int|string|null $team): Builder
    {
        $query = self::table('model_has_roles', 'a')
            ->join(Settings::table('roles').' as r', 'r.id', '=', 'a.role_id')
            ->where('a.model_type', $morphClass)
            ->where('r.scope', $scope)
            ->where('r.is_active', true)
            ->when($roleKeys !== null, fn (Builder $query): Builder => $query->whereIn('r.id', $roleKeys));

        if (Settings::teamsEnabled()) {
            $teamKey = Settings::teamKey();
            $query->where(fn (Builder $query): Builder => $query->where("r.{$teamKey}", $team)->orWhereNull("r.{$teamKey}"));
        }

        return self::inForce(self::inTeam(self::notDeleted($query, 'roles', 'r'), $team));
    }

    /**
     * Leaves out soft-deleted rows when the configured model of that table uses SoftDeletes.
     *
     * @param  'roles'|'permissions'  $table
     */
    public static function notDeleted(Builder $query, string $table, ?string $alias = null): Builder
    {
        $column = Settings::deletedAtColumn($table);

        return $column === null ? $query : $query->whereNull($alias === null ? $column : "{$alias}.{$column}");
    }

    public static function date(mixed $value): ?CarbonInterface
    {
        if ($value === null) {
            return null;
        }

        return $value instanceof DateTimeInterface ? Date::instance($value) : Date::parse((string) $value);
    }

    /** Null is permanent, so it wins. */
    public static function later(?CarbonInterface $first, ?CarbonInterface $second): ?CarbonInterface
    {
        if ($first === null || $second === null) {
            return null;
        }

        return $first->greaterThan($second) ? $first : $second;
    }

    public static function inForceAt(?CarbonInterface $expiresAt, CarbonInterface $now): bool
    {
        return $expiresAt === null || $expiresAt->greaterThan($now);
    }

    private static function inTeam(Builder $query, int|string|null $team): Builder
    {
        return Settings::teamsEnabled() ? $query->where('a.'.Settings::teamKey(), $team) : $query;
    }

    private static function inForce(Builder $query): Builder
    {
        $now = Date::now();

        return $query->where(fn (Builder $query): Builder => $query->whereNull('a.expires_at')->orWhere('a.expires_at', '>', $now));
    }

    private static function connection(): Connection
    {
        $model = Settings::roleModel();

        return (new $model)->getConnection();
    }
}
