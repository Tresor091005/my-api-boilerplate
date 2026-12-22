<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Lahatre\Sentinel\Exceptions\SentinelException;
use Lahatre\Sentinel\Facades\Sentinel;
use Lahatre\Sentinel\Tests\Support\User;

beforeEach(function (): void {
    $this->travelTo(Date::parse('2026-12-16 10:00:00'));
    $this->permissions(['sale.approve', 'sale.confirm']);
    $this->role('seller', ['sale.confirm']);
});

it('stops granting an expired access, direct or through a role', function (): void {
    $user = $this->user();
    $user->givePermissionUntil(Date::now()->addHour(), 'sale.approve');
    $user->assignRoleUntil(Date::now()->addHour(), 'seller');

    expect($user->permissionNames())->toEqualCanonicalizing(['sale.approve', 'sale.confirm'])
        ->and($user->hasRole('seller'))->toBeTrue();

    $this->travel(2)->hours();
    Sentinel::flush();

    expect($user->permissionNames())->toBe([])
        ->and($user->hasPermission('sale.approve'))->toBeFalse()
        ->and($user->hasRole('seller'))->toBeFalse()
        ->and($user->roleNames())->toBe([])
        ->and(User::withRole('seller')->count())->toBe(0)
        ->and(User::withPermission('sale.approve')->count())->toBe(0)
        ->and($user->roles()->count())->toBe(1);
});

it('stops granting during the request without a new query', function (): void {
    $user = $this->user();
    $user->givePermissionUntil(Date::now()->addMinute(), 'sale.approve');
    $user->assignRoleUntil(Date::now()->addMinute(), 'seller');
    expect($user->hasPermission('sale.approve'))->toBeTrue()
        ->and($user->hasRole('seller'))->toBeTrue();

    $this->travel(2)->minutes();

    expect($this->countQueries(function () use ($user): void {
        expect($user->hasPermission('sale.confirm'))->toBeFalse()
            ->and($user->hasRole('seller'))->toBeFalse()
            ->and($user->directPermissionNames())->toBe([]);
    }))->toBe(1);
});

it('keeps a name given by a permanent row after an expiring one ends', function (): void {
    $this->role('manager', ['sale.confirm']);
    $user = $this->user();
    $user->assignRoleUntil(Date::now()->addMinute(), 'seller');
    $user->assignRole('manager');
    $user->givePermission('sale.confirm');
    $user->hasPermission('sale.confirm');

    $this->travel(2)->minutes();

    expect($user->hasPermission('sale.confirm'))->toBeTrue()
        ->and($user->roleNames())->toBe(['manager']);
});

it('lets the last give set the end date', function (): void {
    $user = $this->user();
    $user->givePermissionUntil(Date::now()->addDay(), 'sale.approve');
    expect(DB::table('model_has_permissions')->value('expires_at'))->toBe('2026-12-17 10:00:00');

    $user->givePermission('sale.approve');
    expect(DB::table('model_has_permissions')->value('expires_at'))->toBeNull();

    $user->assignRole('seller');
    $user->assignRoleUntil(Date::now()->addDays(2), 'seller');
    expect(DB::table('model_has_roles')->value('expires_at'))->toBe('2026-12-18 10:00:00');
});

it('refuses an end date that is not in the future', function (): void {
    $user = $this->user();

    expect(fn () => $user->givePermissionUntil(Date::now()->subMinute(), 'sale.approve'))->toThrow(SentinelException::class)
        ->and(fn () => $user->assignRoleUntil(Date::now(), 'seller'))->toThrow(SentinelException::class)
        ->and(fn () => $user->syncRoles(['seller' => Date::now()->subDay()]))->toThrow(SentinelException::class)
        ->and(DB::table('model_has_roles')->count())->toBe(0);
});

it('keeps the end dates of kept rows on a list sync', function (): void {
    $this->role('manager');
    $user = $this->user();
    $user->assignRoleUntil(Date::now()->addDay(), 'seller');

    $user->syncRoles('seller', 'manager');

    expect(DB::table('model_has_roles')->pluck('expires_at')->all())->toEqualCanonicalizing(['2026-12-17 10:00:00', null]);
});

it('sets each listed end date exactly on a map sync', function (): void {
    $this->role('manager');
    $this->role('auditor');
    $user = $this->user();
    $user->assignRoleUntil(Date::now()->addDay(), 'seller');
    $user->assignRole('auditor');

    $user->syncRoles(['seller' => null, 'manager' => Date::now()->addDays(3)]);

    expect(DB::table('model_has_roles')->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
        ->pluck('expires_at', 'name')->all())->toEqual(['seller' => null, 'manager' => '2026-12-19 10:00:00']);

    $user->syncPermissions(['sale.approve' => Date::now()->addHour()]);
    expect(DB::table('model_has_permissions')->value('expires_at'))->toBe('2026-12-16 11:00:00');
});

it('gives each listed access its own end date on a map give, and leaves the others', function (): void {
    $this->role('manager');
    $this->role('auditor');
    $user = $this->user();
    $user->assignRole('auditor');
    $user->assignRoleUntil(Date::now()->addDay(), 'seller');

    $user->assignRole(['seller' => null, 'manager' => Date::now()->addDays(3)]);
    $user->givePermission(['sale.approve' => Date::now()->addHour()]);

    expect(DB::table('model_has_roles')->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
        ->pluck('expires_at', 'name')->all())->toEqualCanonicalizing(['auditor' => null, 'seller' => null, 'manager' => '2026-12-19 10:00:00'])
        ->and(DB::table('model_has_permissions')->value('expires_at'))->toBe('2026-12-16 11:00:00')
        ->and(fn () => $user->assignRole(['auditor' => Date::now()->subDay()]))->toThrow(SentinelException::class)
        ->and($user->roleNames())->toEqualCanonicalizing(['auditor', 'seller', 'manager']);
});

it('reads a null end date on the Until methods as permanent', function (): void {
    $user = $this->user();
    $user->assignRoleUntil(Date::now()->addDay(), 'seller');

    $user->assignRoleUntil(null, 'seller')->givePermissionUntil(null, 'sale.approve');

    expect(DB::table('model_has_roles')->value('expires_at'))->toBeNull()
        ->and(DB::table('model_has_permissions')->value('expires_at'))->toBeNull();
});

it('prunes only expired rows, from both tables', function (): void {
    $user = $this->user();
    $user->givePermissionUntil(Date::now()->addMinute(), 'sale.approve');
    $user->givePermission('sale.confirm');
    $user->assignRoleUntil(Date::now()->addMinute(), 'seller');

    $this->travel(2)->minutes();

    expect(Sentinel::pruneExpired())->toBe(2)
        ->and(DB::table('model_has_permissions')->count())->toBe(1)
        ->and(DB::table('model_has_roles')->count())->toBe(0);
});
