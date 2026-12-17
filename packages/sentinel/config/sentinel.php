<?php

declare(strict_types=1);

use Lahatre\Sentinel\Models\Permission;
use Lahatre\Sentinel\Models\Role;

return [
    'models' => [
        'role'       => Role::class,
        'permission' => Permission::class,
    ],

    'table_names' => [
        'roles'                 => 'roles',
        'permissions'           => 'permissions',
        'role_has_permissions'  => 'role_has_permissions',
        'model_has_roles'       => 'model_has_roles',
        'model_has_permissions' => 'model_has_permissions',
    ],

    // Read by the migration: set before migrating.
    'teams' => [
        'enabled'     => false,
        'foreign_key' => 'team_id',
    ],

    // int, uuid or ulid: the type of every key column the migration creates. Read by the migration.
    'key_type' => 'int',

    // Scope used when no runtime scope is set, and scope of roles and permissions created without one.
    'default_scope' => 'default',
];
