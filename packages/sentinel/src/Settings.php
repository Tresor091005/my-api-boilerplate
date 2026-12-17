<?php

declare(strict_types=1);

namespace Lahatre\Sentinel;

use Illuminate\Database\Eloquent\SoftDeletes;
use Lahatre\Sentinel\Exceptions\SentinelException;
use Lahatre\Sentinel\Models\Permission;
use Lahatre\Sentinel\Models\Role;

/**
 * Typed access to config/sentinel.php.
 */
final class Settings
{
    /** @return class-string<Role> */
    public static function roleModel(): string
    {
        return config('sentinel.models.role', Role::class);
    }

    /** @return class-string<Permission> */
    public static function permissionModel(): string
    {
        return config('sentinel.models.permission', Permission::class);
    }

    /**
     * The deleted-at column when the configured model of that table uses SoftDeletes, else null.
     *
     * @param  'roles'|'permissions'  $table
     */
    public static function deletedAtColumn(string $table): ?string
    {
        $model = $table === 'roles' ? self::roleModel() : self::permissionModel();

        if (!in_array(SoftDeletes::class, class_uses_recursive($model), true)) {
            return null;
        }

        $instance = new $model;

        return method_exists($instance, 'getDeletedAtColumn') ? $instance->getDeletedAtColumn() : 'deleted_at';
    }

    /** @param 'roles'|'permissions'|'role_has_permissions'|'model_has_roles'|'model_has_permissions' $table */
    public static function table(string $table): string
    {
        return config("sentinel.table_names.{$table}", $table);
    }

    public static function teamsEnabled(): bool
    {
        return (bool) config('sentinel.teams.enabled', false);
    }

    public static function teamKey(): string
    {
        return config('sentinel.teams.foreign_key', 'team_id');
    }

    /** @return 'int'|'uuid'|'ulid' */
    public static function keyType(): string
    {
        $keyType = config('sentinel.key_type', 'int');

        if (!in_array($keyType, ['int', 'uuid', 'ulid'], true)) {
            throw SentinelException::invalidKeyType((string) $keyType);
        }

        return $keyType;
    }

    /** The value standing for "no team" in the unique index of roles: it must fit the key column type. */
    public static function emptyTeamKey(): int|string
    {
        return match (self::keyType()) {
            'int'  => 0,
            'uuid' => '00000000-0000-0000-0000-000000000000',
            'ulid' => '',
        };
    }

    public static function defaultScope(): string
    {
        return (string) (config('sentinel.default_scope') ?? 'default');
    }
}
