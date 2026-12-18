<?php

declare(strict_types=1);

use Lahatre\Iam\Models\Permission;
use Lahatre\Iam\Models\Role;

return [
    'models' => [
        'role'       => Role::class,
        'permission' => Permission::class,
    ],

    'table_names' => [
        'roles'                 => 'iam_roles',
        'permissions'           => 'iam_permissions',
        'role_has_permissions'  => 'iam_role_has_permissions',
        'model_has_roles'       => 'iam_model_has_roles',
        'model_has_permissions' => 'iam_model_has_permissions',
    ],

    // Read by the migration. A role's team is its organization; built-in roles have none.
    'teams' => [
        'enabled'     => true,
        'foreign_key' => 'team_id',
    ],

    'key_type' => 'uuid',

    'default_scope' => 'default',
];
