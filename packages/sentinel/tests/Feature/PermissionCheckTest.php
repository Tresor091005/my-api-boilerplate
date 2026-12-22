<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Lahatre\Sentinel\Exceptions\UnknownPermission;
use Lahatre\Sentinel\Facades\Sentinel;
use Lahatre\Sentinel\Settings;
use Lahatre\Sentinel\Tests\Support\Ability;
use Lahatre\Sentinel\Tests\Support\CustomRole;

beforeEach(function (): void {
    $this->permissions(['sale.approve', 'sale.confirm', 'sale.cancel', '0']);
});

it('grants direct permissions and permissions through roles', function (): void {
    $user = $this->user();
    $user->givePermission('sale.approve');
    $user->assignRole($this->role('seller', ['sale.confirm']));

    expect($user->hasPermission('sale.approve'))->toBeTrue()
        ->and($user->hasPermission('sale.confirm'))->toBeTrue()
        ->and($user->hasPermission('sale.cancel'))->toBeFalse()
        ->and($user->hasPermission(Ability::SaleApprove))->toBeTrue()
        ->and($user->hasAnyPermission('sale.cancel', 'sale.confirm'))->toBeTrue()
        ->and($user->hasAnyPermission('sale.cancel'))->toBeFalse()
        ->and($user->hasAllPermissions('sale.approve', Ability::SaleConfirm))->toBeTrue()
        ->and($user->hasAllPermissions(['sale.approve', 'sale.cancel']))->toBeFalse();
});

it('tells the two paths apart and lists a name once', function (): void {
    $user = $this->user();
    $user->givePermission('sale.approve', 'sale.confirm');
    $user->assignRole($this->role('seller', ['sale.confirm', 'sale.cancel']));

    expect($user->directPermissionNames())->toEqualCanonicalizing(['sale.approve', 'sale.confirm'])
        ->and($user->permissionNamesViaRoles())->toEqualCanonicalizing(['sale.confirm', 'sale.cancel'])
        ->and($user->permissionNames())->toEqualCanonicalizing(['sale.approve', 'sale.confirm', 'sale.cancel']);
});

it('runs one query for every check of a subject in a request', function (): void {
    $user = $this->user();
    $user->givePermission('sale.approve');
    $user->assignRole($this->role('seller', ['sale.confirm']));

    $queries = $this->countQueries(function () use ($user): void {
        $user->hasPermission('sale.approve');
        $user->hasPermission('sale.confirm');
        $user->hasAnyPermission('sale.approve', 'sale.confirm');
        $user->permissionNames();
        $user->directPermissionNames();
        $user->permissionNamesViaRoles();
    });

    expect($queries)->toBe(1);
});

it('reads again after a write through the package or a flush', function (): void {
    $user = $this->user();
    expect($user->hasPermission('sale.approve'))->toBeFalse();

    $user->givePermission('sale.approve');
    expect($user->hasPermission('sale.approve'))->toBeTrue();

    DB::table('model_has_permissions')->delete();
    expect($user->hasPermission('sale.approve'))->toBeTrue();

    Sentinel::flush();
    expect($user->hasPermission('sale.approve'))->toBeFalse();
});

it('never reads the rows of another subject', function (): void {
    $alice = $this->user();
    $bob = $this->user();
    $bob->givePermission('sale.approve');
    $bob->assignRole($this->role('seller', ['sale.confirm']));

    expect($alice->permissionNames())->toBe([])
        ->and($alice->hasPermission('sale.approve'))->toBeFalse()
        ->and($bob->permissionNames())->toEqualCanonicalizing(['sale.approve', 'sale.confirm']);
});

it('throws on an unknown name outside production', function (): void {
    expect(fn () => $this->user()->hasPermission('sale.aprove'))->toThrow(UnknownPermission::class);
});

it('refuses an unknown name in production without reading the catalog', function (): void {
    $this->inProduction();
    $user = $this->user();
    $user->hasPermission('sale.approve');

    expect($this->countQueries(function () use ($user): void {
        expect($user->hasPermission('sale.aprove'))->toBeFalse();
    }))->toBe(0);
});

it('accepts the string "0" as a name', function (): void {
    $user = $this->user();
    $user->givePermission('0');

    expect($user->hasPermission('0'))->toBeTrue()
        ->and($user->directPermissionNames())->toBe(['0']);
});

it('answers role checks with their own query', function (): void {
    $seller = $this->role('seller');
    $this->role('manager');
    $user = $this->user();
    $user->assignRole($seller);

    $queries = $this->countQueries(function () use ($user, $seller): void {
        expect($user->hasRole('seller'))->toBeTrue()
            ->and($user->hasRole($seller))->toBeTrue()
            ->and($user->hasRole($seller->id))->toBeTrue()
            ->and($user->hasRole('manager'))->toBeFalse()
            ->and($user->hasAnyRole('manager', 'seller'))->toBeTrue()
            ->and($user->hasAllRoles('manager', 'seller'))->toBeFalse()
            ->and($user->roleNames())->toBe(['seller']);
    });

    expect($queries)->toBe(1);
});

it('lets an inactive role grant nothing until it is active again', function (): void {
    $seller = $this->role('seller', ['sale.confirm']);
    $user = $this->user();
    $user->assignRole($seller);

    $seller->update(['is_active' => false]);

    expect($user->hasPermission('sale.confirm'))->toBeFalse()
        ->and($user->hasRole('seller'))->toBeFalse()
        ->and($user->roles()->pluck('name')->all())->toBe(['seller']);

    $seller->update(['is_active' => true]);

    expect($user->hasPermission('sale.confirm'))->toBeTrue()
        ->and($user->hasRole('seller'))->toBeTrue();
});

it('answers questions on a role, active or not, with one query', function (): void {
    $seller = $this->role('seller', ['sale.approve', 'sale.confirm']);
    $seller->update(['is_active' => false]);

    $queries = $this->countQueries(function () use ($seller): void {
        expect($seller->hasPermission('sale.approve'))->toBeTrue()
            ->and($seller->hasPermission(Ability::SaleConfirm))->toBeTrue()
            ->and($seller->hasPermission('sale.cancel'))->toBeFalse()
            ->and($seller->hasAnyPermission('sale.cancel', 'sale.approve'))->toBeTrue()
            ->and($seller->hasAllPermissions('sale.cancel', 'sale.approve'))->toBeFalse()
            ->and($seller->permissionNames())->toEqualCanonicalizing(['sale.approve', 'sale.confirm']);
    });

    expect($queries)->toBe(2)
        ->and(fn () => $seller->hasPermission('sale.aprove'))->toThrow(UnknownPermission::class);
});

it('works when lazy loading is forbidden', function (): void {
    Model::preventLazyLoading();
    $user = $this->user();
    $user->assignRole($this->role('seller', ['sale.confirm']));

    expect($user->fresh()->hasPermission('sale.confirm'))->toBeTrue();
    Model::preventLazyLoading(false);
});

it('uses a custom role model', function (): void {
    config()->set('sentinel.models.role', CustomRole::class);
    $user = $this->user();
    $user->assignRole(CustomRole::create(['name' => 'seller']));

    expect(Settings::roleModel())->toBe(CustomRole::class)
        ->and($user->roles()->first()->label())->toBe('custom:seller');
});
