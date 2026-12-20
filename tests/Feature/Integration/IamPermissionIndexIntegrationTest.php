<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Lahatre\Iam\Models\MemberRole;
use Lahatre\Iam\Models\OrganizationMember;
use Lahatre\Iam\Models\Permission;
use Lahatre\Iam\Models\Role;
use Lahatre\Iam\Models\User;
use Lahatre\Organization\Models\Organization;
use Lahatre\Sentinel\Facades\Sentinel;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->withoutMiddleware(ThrottleRequests::class);
});

it('requires an authenticated organization role to list permissions', function (): void {
    $this->getJson('/v1/iam/permissions')->assertUnauthorized();

    $user = User::factory()->create();
    $this->withToken($user->createToken('permissions-test')->plainTextToken)
        ->getJson('/v1/iam/permissions')
        ->assertForbidden();
});

it('lists every permission, including unassigned permissions', function (): void {
    $organization = Organization::factory()->create();
    $user = User::factory()->create();
    $member = OrganizationMember::factory()->create([
        'organization_id' => $organization->id,
        'user_id'         => $user->id,
    ]);
    $role = Role::factory()->create(['team_id' => $organization->id]);
    $memberRole = MemberRole::factory()->create([
        'organization_id' => $organization->id,
        'member_id'       => $member->id,
        'role_id'         => $role->id,
    ]);
    Sentinel::setTeam($organization->id);
    $token = $user->createToken('permissions-test');
    $token->accessToken->update(['metadata' => [
        'organization_id' => $organization->id,
        'member_id'       => $member->id,
        'member_role_id'  => $memberRole->id,
        'role_id'         => $role->id,
    ]]);

    $first = Permission::factory()->create(['name' => 'catalog_product.create']);
    $second = Permission::factory()->create(['name' => 'catalog_product.view']);
    $listPermission = Permission::factory()->create(['name' => 'iam_permission.view']);

    $this->withToken($token->plainTextToken)
        ->getJson('/v1/iam/permissions')
        ->assertForbidden();

    $memberRole->role->givePermission($listPermission);

    $this->getJson('/v1/iam/permissions')
        ->assertOk()
        ->assertJsonCount(3, 'data')
        ->assertJsonPath('data.0.id', $first->id)
        ->assertJsonPath('data.0.name', $first->name)
        ->assertJsonPath('data.0.title', 'Create catalog_product')
        ->assertJsonPath('data.0.description', 'Allow create catalog_product.')
        ->assertJsonPath('data.1.id', $second->id)
        ->assertJsonPath('data.2.id', $listPermission->id)
        ->assertJsonMissingPath('data.0.guard_name')
        ->assertJsonMissingPath('data.0.scope');
});

it('describes permissions in the request locale from their name', function (): void {
    $organization = Organization::factory()->create();
    $user = User::factory()->create();
    $member = OrganizationMember::factory()->create(['organization_id' => $organization->id, 'user_id' => $user->id]);
    $role = Role::factory()->create(['team_id' => $organization->id]);
    $memberRole = MemberRole::factory()->create([
        'organization_id' => $organization->id,
        'member_id'       => $member->id,
        'role_id'         => $role->id,
    ]);
    Sentinel::setTeam($organization->id);
    $memberRole->role->givePermission(Permission::factory()->create(['name' => 'iam_permission.view']));
    $token = $user->createToken('permissions-test');
    $token->accessToken->update(['metadata' => [
        'organization_id' => $organization->id,
        'member_id'       => $member->id,
        'member_role_id'  => $memberRole->id,
        'role_id'         => $role->id,
    ]]);
    app('translator')->addLines([
        'console.permissions.title'       => ':model : :action',
        'console.permissions.description' => 'Autoriser :action sur :model.',
    ], 'fr', 'iam');

    $this->withToken($token->plainTextToken)
        ->getJson('/v1/iam/permissions')
        ->assertOk()
        ->assertJsonPath('data.0.title', 'View iam_permission')
        ->assertJsonPath('data.0.description', 'Allow view iam_permission.');

    $this->withHeader('X-Language', 'fr');

    $this->getJson('/v1/iam/permissions')
        ->assertOk()
        ->assertJsonPath('data.0.title', 'iam_permission : View')
        ->assertJsonPath('data.0.description', 'Autoriser view sur iam_permission.');
});
