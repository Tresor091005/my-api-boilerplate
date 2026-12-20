<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Lahatre\Iam\Models\MemberRole;
use Lahatre\Iam\Models\OrganizationMember;
use Lahatre\Iam\Models\Permission;
use Lahatre\Iam\Models\Role;
use Lahatre\Iam\Models\User;
use Lahatre\Master\Models\Unit;
use Lahatre\Master\Models\UnitGroup;
use Lahatre\Organization\Models\Organization;
use Lahatre\Sentinel\Facades\Sentinel;

uses(DatabaseTransactions::class);

beforeEach(function (): void {
    $this->withoutMiddleware(ThrottleRequests::class);

    Sentinel::flush();

    foreach (['master_unit.create', 'master_unit.update'] as $permission) {
        Permission::query()->firstOrCreate(['name' => $permission]);
    }

    $this->organization = Organization::factory()->create();
    Sentinel::setTeam($this->organization->id);

    $user = User::factory()->create();
    $member = OrganizationMember::create(['user_id' => $user->id, 'organization_id' => $this->organization->id]);
    $this->role = Role::query()->create(['name' => 'unit-writer', 'team_id' => $this->organization->id]);
    $memberRole = MemberRole::create([
        'organization_id' => $this->organization->id,
        'member_id'       => $member->id,
        'role_id'         => $this->role->id,
    ]);

    $token = $user->createToken('unit-writer');
    $token->accessToken->update(['metadata' => [
        'organization_id' => $this->organization->id,
        'member_id'       => $member->id,
        'member_role_id'  => $memberRole->id,
        'role_id'         => $this->role->id,
    ]]);
    $this->withToken($token->plainTextToken);

    $this->group = UnitGroup::factory()->create(['organization_id' => $this->organization->id, 'is_builtin' => false]);
    $this->unit = Unit::factory()->create(['organization_id' => $this->organization->id, 'group_id' => $this->group->id]);
});

function newUnitPayload(UnitGroup $group): array
{
    return ['group_id' => $group->id, 'units' => [['name' => 'New unit', 'ratio' => 2]]];
}

function changedUnitPayload(UnitGroup $group, Unit $unit): array
{
    return ['group_id' => $group->id, 'units' => [['id' => $unit->id, 'name' => 'Renamed unit']]];
}

it('lets a create-only role add units but not change existing ones', function (): void {
    $this->role->givePermission('master_unit.create');

    $this->postJson('/v1/master/units/upsert', newUnitPayload($this->group))->assertNoContent();
    $this->postJson('/v1/master/units/upsert', changedUnitPayload($this->group, $this->unit))->assertForbidden();
});

it('lets an update-only role change existing units but not add new ones', function (): void {
    $this->role->givePermission('master_unit.update');

    $this->postJson('/v1/master/units/upsert', changedUnitPayload($this->group, $this->unit))->assertNoContent();
    $this->postJson('/v1/master/units/upsert', newUnitPayload($this->group))->assertForbidden();
});

it('requires both permissions when a payload adds and changes units', function (): void {
    $payload = ['group_id' => $this->group->id, 'units' => [
        ['id' => $this->unit->id, 'name' => 'Renamed unit'],
        ['name' => 'New unit', 'ratio' => 2],
    ]];

    $this->role->givePermission('master_unit.create');
    $this->postJson('/v1/master/units/upsert', $payload)->assertForbidden();

    $this->role->givePermission('master_unit.update');
    Sentinel::flush();
    $this->postJson('/v1/master/units/upsert', $payload)->assertNoContent();
});
