<?php

declare(strict_types=1);

return [
    'unknown_permission'      => 'Permission [:name] does not exist in scope [:scope].',
    'unknown_role'            => 'Role [:name] does not exist in scope [:scope].',
    'wrong_scope'             => ':kind [:name] belongs to scope [:actual], not [:expected].',
    'role_of_another_team'    => 'Role [:name] belongs to another team.',
    'team_required'           => 'Teams are enabled: set a team with Sentinel::setTeam() before checking or changing access.',
    'teams_disabled'          => 'Teams are disabled: no team can be set or given.',
    'role_team_required'      => 'Teams are enabled: create a role with an explicit team key, null for a global role.',
    'role_name_taken'         => 'Role [:name] would share its name with a :other role of scope [:scope].',
    'expiry_not_in_future'    => 'An access cannot end at :date, which is not in the future.',
    'invalid_permission_name' => 'Permission name [:name] must be lowercase segments of letters, digits and underscores joined by dots, such as sale.approve.',
    'invalid_value'           => 'A :kind cannot be given as a value of type :type.',
    'invalid_key_type'        => 'sentinel.key_type must be int, uuid or ulid, [:type] given.',
];
