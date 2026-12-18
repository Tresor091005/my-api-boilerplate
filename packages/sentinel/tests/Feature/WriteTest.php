<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Lahatre\Sentinel\Exceptions\SentinelException;
use Lahatre\Sentinel\Exceptions\UnknownPermission;
use Lahatre\Sentinel\Facades\Sentinel;
use Lahatre\Sentinel\Models\Permission;
use Lahatre\Sentinel\Models\Role;
use Lahatre\Sentinel\Tests\Support\Ability;
use Lahatre\Sentinel\Tests\Support\SoftDeletingUser;
use Lahatre\Sentinel\Tests\Support\User;

beforeEach(function (): void {
    $this->permissions(['sale.approve', 'sale.confirm', 'sale.cancel']);
});

it('gives permissions in every accepted form', function (): void {
    $user = $this->user();
    $approve = Permission::query()->where('name', 'sale.approve')->firstOrFail();
    $cancel = Permission::query()->where('name', 'sale.cancel')->firstOrFail();

    $user->givePermission($approve->id, collect([Ability::SaleConfirm]), [$cancel]);

    expect($user->directPermissionNames())->toEqualCanonicalizing(['sale.approve', 'sale.confirm', 'sale.cancel']);
});

it('revokes and syncs permissions', function (): void {
    $user = $this->user();
    $user->givePermission('sale.approve', 'sale.confirm');

    $user->revokePermission('sale.approve');
    expect($user->directPermissionNames())->toBe(['sale.confirm']);

    $user->syncPermissions(['sale.approve', 'sale.cancel']);
    expect($user->directPermissionNames())->toEqualCanonicalizing(['sale.approve', 'sale.cancel']);
});

it('assigns, removes and syncs roles', function (): void {
    $seller = $this->role('seller');
    $manager = $this->role('manager');
    $this->role('auditor');
    $user = $this->user();

    $user->assignRole('seller', $manager->id);
    expect($user->roleNames())->toEqualCanonicalizing(['seller', 'manager']);

    $user->removeRole($seller);
    expect($user->roleNames())->toBe(['manager']);

    $user->syncRoles(collect(['auditor', 'seller']));
    expect($user->roleNames())->toEqualCanonicalizing(['auditor', 'seller']);
});

it('treats giving twice as a no-op', function (): void {
    $user = $this->user();
    $user->givePermission('sale.approve');
    $user->givePermission('sale.approve');
    $user->assignRole($this->role('seller'));
    $user->assignRole('seller');

    expect(DB::table('model_has_permissions')->count())->toBe(1)
        ->and(DB::table('model_has_roles')->count())->toBe(1);
});

it('leaves rows unchanged when a sync holds one bad value', function (): void {
    $user = $this->user();
    $user->givePermission('sale.approve');

    expect(fn () => $user->syncPermissions('sale.confirm', 'sale.unknown'))->toThrow(UnknownPermission::class)
        ->and($user->directPermissionNames())->toBe(['sale.approve']);
});

it('throws on unknown or wrong-scope values in every environment', function (): void {
    $this->inProduction();
    $this->permissions(['order.create'], 'customer');
    $customerPermission = Permission::query()->where('scope', 'customer')->firstOrFail();
    $customerRole = $this->role('vip', [], ['scope' => 'customer']);
    $user = $this->user();

    expect(fn () => $user->givePermission('sale.unknown'))->toThrow(UnknownPermission::class)
        ->and(fn () => $user->assignRole('unknown'))->toThrow(SentinelException::class)
        ->and(fn () => $user->givePermission('order.create'))->toThrow(UnknownPermission::class)
        ->and(fn () => $user->givePermission($customerPermission))->toThrow(SentinelException::class)
        ->and(fn () => $user->givePermission($customerPermission->id))->toThrow(SentinelException::class)
        ->and(fn () => $user->assignRole($customerRole))->toThrow(SentinelException::class)
        ->and(fn () => $user->givePermission(1.5))->toThrow(SentinelException::class);
});

it('keeps a role to the permissions of its scope', function (): void {
    $this->permissions(['order.create'], 'customer');
    $seller = $this->role('seller');

    expect(fn () => $seller->givePermission('order.create'))->toThrow(UnknownPermission::class);
});

it('waits for the first save of a subject, without touching other instances', function (): void {
    $seller = $this->role('seller', ['sale.confirm']);
    $pending = new User;
    $pending->assignRole($seller)->givePermission('sale.approve');
    $other = $this->user();

    expect(DB::table('model_has_roles')->count())->toBe(0);

    $pending->save();

    expect($pending->permissionNames())->toEqualCanonicalizing(['sale.approve', 'sale.confirm'])
        ->and($other->permissionNames())->toBe([]);
});

it('keeps the number of queries of a write independent of the number of values', function (): void {
    $this->permissions(['a', 'b', 'c', 'd', 'e', 'f']);
    $user = $this->user();
    $user->givePermission('a', 'b');

    expect($this->countQueries(fn () => $user->givePermission('c', 'd', 'e', 'f')))->toBe(3)
        ->and($this->countQueries(fn () => $user->syncPermissions('a', 'f', 'sale.approve')))->toBe(4)
        ->and($this->countQueries(fn () => $user->revokePermission('a', 'f')))->toBe(2);
});

it('removes assignment rows on delete, and keeps them on soft delete', function (): void {
    $this->role('seller');
    $soft = SoftDeletingUser::create();
    $soft->assignRole('seller')->givePermission('sale.approve');
    $soft->delete();

    expect(DB::table('model_has_roles')->count())->toBe(1)
        ->and(DB::table('model_has_permissions')->count())->toBe(1);

    $soft->forceDelete();

    expect(DB::table('model_has_roles')->count())->toBe(0)
        ->and(DB::table('model_has_permissions')->count())->toBe(0);
});

it('relies on foreign keys when a role or a permission is deleted', function (): void {
    if (DB::getDriverName() === 'sqlite') {
        DB::statement('PRAGMA foreign_keys = ON');
    }
    $seller = $this->role('seller', ['sale.confirm']);
    $user = $this->user();
    $user->assignRole($seller)->givePermission('sale.approve');

    $seller->delete();
    Permission::query()->where('name', 'sale.approve')->delete();

    expect(DB::table('model_has_roles')->count())->toBe(0)
        ->and(DB::table('role_has_permissions')->count())->toBe(0)
        ->and(DB::table('model_has_permissions')->count())->toBe(0)
        ->and($user->permissionNames())->toBe([]);
});

it('gives, revokes and syncs the permissions of a role', function (): void {
    $seller = $this->role('seller');
    $seller->givePermission('sale.approve', 'sale.confirm');
    $seller->revokePermission('sale.approve');
    expect($seller->permissionNames())->toBe(['sale.confirm']);

    $seller->syncPermissions('sale.cancel');
    expect($seller->permissionNames())->toBe(['sale.cancel']);
});

it('takes the configured default scope at creation, never the runtime scope', function (): void {
    Sentinel::useScope('customer');
    config()->set('sentinel.default_scope', 'staff');

    expect($this->role('seller')->scope)->toBe('staff')
        ->and(Permission::create(['name' => 'x'])->scope)->toBe('staff')
        ->and(Permission::create(['name' => 'y', 'scope' => 'customer'])->scope)->toBe('customer');
});

it('refuses a team key while teams are disabled', function (): void {
    expect(function (): void {
        $this->role('seller', [], ['team_id' => null]);
    })->toThrow(SentinelException::class);
});

it('trims and collapses spaces in role names', function (): void {
    $role = $this->role("  Caissier \t  principal ");
    $role->update(['name' => ' Chef  de rayon']);

    expect($role->fresh()->name)->toBe('Chef de rayon');
});

it('keeps the case of role names, so names differing only by case may coexist', function (): void {
    $this->role('Chef de rayon');

    expect($this->role('chef de rayon')->exists)->toBeTrue();
})->skip(fn (): bool => str_starts_with((string) getenv('SENTINEL_TEST_DATABASE_URL'), 'mysql'), 'MySQL _ci collations ignore case');

it('refuses a permission name outside the lowercase dotted format, on create and rename', function (string $name): void {
    expect(fn () => Permission::create(['name' => $name]))->toThrow(SentinelException::class);
})->with(['Sale.approve', 'sale approve', ' sale.approve', 'sale-approve', 'sale..approve', '.sale', 'sale.', 'vente.approuvée', '']);

it('accepts lowercase dotted permission names and checks renames', function (): void {
    $this->permissions(['sale', 'tax_tax.create', 'v2.sale_line.update']);
    $permission = Permission::where('name', 'sale')->firstOrFail();

    expect(Permission::count())->toBe(6)
        ->and(fn () => $permission->update(['name' => 'Sale']))->toThrow(SentinelException::class);
});

it('gives new roles and permissions the default scope even with model events off', function (): void {
    config()->set('sentinel.default_scope', 'staff');

    [$permission, $role] = Permission::withoutEvents(fn (): array => [
        Permission::create(['name' => 'stock.count']),
        Role::create(['name' => 'counter']),
    ]);

    expect($permission->fresh()->scope)->toBe('staff')
        ->and($role->fresh()->scope)->toBe('staff');
});
