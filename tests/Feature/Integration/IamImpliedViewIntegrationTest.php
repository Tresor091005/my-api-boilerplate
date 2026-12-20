<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Gate;
use Lahatre\Catalog\Models\Product;
use Lahatre\Catalog\Policies\ProductPolicy;
use Lahatre\Iam\Models\MemberRole;
use Lahatre\Iam\Models\OrganizationMember;
use Lahatre\Iam\Models\Permission;
use Lahatre\Iam\Models\Role;
use Lahatre\Iam\Models\User;
use Lahatre\Organization\Models\Organization;
use Lahatre\Sentinel\Facades\Sentinel;
use Lahatre\Shared\Policies\Permissions;

uses(DatabaseTransactions::class);

/** The product policy, with update not granting view. */
#[Permissions(['view', 'create', 'update', 'delete', 'manage_prices', 'create_variant', 'update_variant', 'delete_variant'], withoutView: ['update'])]
class ProductPolicyWithoutUpdateView extends ProductPolicy {}

beforeEach(function (): void {
    $this->withoutMiddleware(ThrottleRequests::class);

    Sentinel::flush();

    foreach (['catalog_product.view', 'catalog_product.update', 'iam_role.view'] as $permission) {
        Permission::query()->firstOrCreate(['name' => $permission]);
    }

    $this->organization = Organization::factory()->create();
    Sentinel::setTeam($this->organization->id);

    $user = User::factory()->create();
    $member = OrganizationMember::create(['user_id' => $user->id, 'organization_id' => $this->organization->id]);
    $this->role = Role::query()->create(['name' => 'implied-view', 'team_id' => $this->organization->id]);
    $memberRole = MemberRole::create([
        'organization_id' => $this->organization->id,
        'member_id'       => $member->id,
        'role_id'         => $this->role->id,
    ]);

    $token = $user->createToken('implied-view');
    $token->accessToken->update(['metadata' => [
        'organization_id' => $this->organization->id,
        'member_id'       => $member->id,
        'member_role_id'  => $memberRole->id,
        'role_id'         => $this->role->id,
    ]]);
    $this->withToken($token->plainTextToken);

    $this->product = Product::factory()->create(['organization_id' => $this->organization->id]);
});

it('lets another action of the model grant its view', function (): void {
    $this->role->givePermission('catalog_product.update');

    $this->getJson('/v1/catalog/products')->assertOk();
    $this->getJson("/v1/catalog/products/{$this->product->id}")->assertOk();
});

it('does not grant view through an action listed in withoutView', function (): void {
    Gate::policy(Product::class, ProductPolicyWithoutUpdateView::class);
    $this->role->givePermission('catalog_product.update');

    $this->getJson('/v1/catalog/products')->assertForbidden();
    $this->getJson("/v1/catalog/products/{$this->product->id}")->assertForbidden();
});

it('keeps only an explicit view once every other action is removed', function (): void {
    $this->role->givePermission('catalog_product.update');
    $this->getJson('/v1/catalog/products')->assertOk();

    $this->role->revokePermission('catalog_product.update');
    Sentinel::flush();

    $this->getJson('/v1/catalog/products')->assertForbidden();

    $this->role->givePermission('catalog_product.view');
    Sentinel::flush();

    $this->getJson('/v1/catalog/products')->assertOk();
});

it('answers the implied view among current permissions but not among the role permissions', function (): void {
    $this->role->givePermission(['catalog_product.update', 'iam_role.view']);

    $current = $this->getJson('/v1/auth/current-permissions')->assertOk()->json('data.*.name');
    $stored = $this->getJson("/v1/iam/roles/{$this->role->id}?include=permissions")->assertOk()->json('data.permissions.*.name');

    expect($current)->toBe(['catalog_product.update', 'catalog_product.view', 'iam_role.view'])
        ->and($stored)->toEqualCanonicalizing(['catalog_product.update', 'iam_role.view']);
});
