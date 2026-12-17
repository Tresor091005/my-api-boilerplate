<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Lahatre\Sentinel\Exceptions\SentinelException;
use Lahatre\Sentinel\Exceptions\UnknownPermission;
use Lahatre\Sentinel\Facades\Sentinel;
use Lahatre\Sentinel\Tests\Support\SoftDeletingPermission;
use Lahatre\Sentinel\Tests\Support\SoftDeletingRole;
use Lahatre\Sentinel\Tests\Support\User;

beforeEach(function (): void {
    $this->migrateSentinel(['models.role' => SoftDeletingRole::class, 'models.permission' => SoftDeletingPermission::class]);
    $this->permissions(['sale.approve', 'sale.confirm']);
});

it('stops granting a soft-deleted role, everywhere, until it is restored', function (): void {
    $seller = $this->role('seller', ['sale.approve']);
    $user = $this->user();
    $user->assignRole($seller);

    $seller->delete();

    expect($user->hasPermission('sale.approve'))->toBeFalse()
        ->and($user->hasRole('seller'))->toBeFalse()
        ->and(fn () => User::withRole('seller')->get())->toThrow(SentinelException::class)
        ->and(User::withPermission('sale.approve')->count())->toBe(0)
        ->and(fn () => $user->assignRole('seller'))->toThrow(SentinelException::class)
        ->and(fn () => $user->assignRole($seller))->toThrow(SentinelException::class);

    $seller->restore();

    expect($user->hasPermission('sale.approve'))->toBeTrue()
        ->and($user->hasRole('seller'))->toBeTrue();
});

it('treats a soft-deleted permission as unknown', function (): void {
    $role = $this->role('seller', ['sale.approve', 'sale.confirm']);
    $user = $this->user();
    $user->assignRole($role)->givePermission('sale.approve');

    SoftDeletingPermission::where('name', 'sale.approve')->firstOrFail()->delete();

    expect(fn () => $user->hasPermission('sale.approve'))->toThrow(UnknownPermission::class)
        ->and(fn () => $role->hasPermission('sale.approve'))->toThrow(UnknownPermission::class)
        ->and($user->permissionNames())->toBe(['sale.confirm'])
        ->and(fn () => $user->givePermission('sale.approve'))->toThrow(UnknownPermission::class);

    $this->inProduction();
    Sentinel::flush();

    expect($user->hasPermission('sale.approve'))->toBeFalse();
});

it('frees the name of a soft-deleted role or permission', function (): void {
    $this->role('seller')->delete();
    SoftDeletingPermission::where('name', 'sale.approve')->firstOrFail()->delete();

    expect($this->role('seller')->exists)->toBeTrue()
        ->and(SoftDeletingPermission::create(['name' => 'sale.approve'])->exists)->toBeTrue()
        ->and(function (): void {
            $this->role('seller');
        })->toThrow(QueryException::class);
});

it('frees the name of a soft-deleted global role across teams', function (): void {
    $this->migrateSentinel(['teams.enabled' => true]);
    $this->permissions(['sale.approve']);
    $this->role('owner', [], ['team_id' => null])->delete();

    expect($this->role('owner', [], ['team_id' => $this->team(1)])->exists)->toBeTrue()
        ->and(function (): void {
            $this->role('owner', [], ['team_id' => null]);
        })->toThrow(SentinelException::class);
});
