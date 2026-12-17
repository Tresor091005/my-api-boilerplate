<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Lahatre\Sentinel\Exceptions\SentinelException;
use Lahatre\Sentinel\Facades\Sentinel;
use Lahatre\Sentinel\Models\Role;
use Lahatre\Sentinel\Tests\Support\User;

beforeEach(function (): void {
    $this->migrateSentinel(['teams.enabled' => true]);
    $this->permissions(['sale.approve', 'sale.confirm']);
});

it('keeps assignments of the same role in two teams apart', function (): void {
    $seller = $this->role('seller', ['sale.confirm'], ['team_id' => null]);
    $user = $this->user();

    Sentinel::withTeam($this->team(1), fn () => $user->assignRole($seller));
    Sentinel::withTeam($this->team(2), fn () => $user->assignRole($seller)->givePermission('sale.approve'));
    Sentinel::withTeam($this->team(2), fn () => $user->syncRoles([]));

    expect(Sentinel::withTeam($this->team(1), fn () => $user->permissionNames()))->toBe(['sale.confirm'])
        ->and(Sentinel::withTeam($this->team(2), fn () => $user->permissionNames()))->toBe(['sale.approve'])
        ->and(Sentinel::withTeam($this->team(2), fn () => $user->roles()->pluck('name')->all()))->toBe([]);
});

it('lets a global role be given in every team and a team role only in its team', function (): void {
    $global = $this->role('owner', ['sale.approve'], ['team_id' => null]);
    $teamRole = $this->role('cashier', [], ['team_id' => $this->team(1)]);
    $user = $this->user();

    Sentinel::setTeam($this->team(1));
    $user->assignRole('owner', 'cashier');
    expect($user->roleNames())->toEqualCanonicalizing(['owner', 'cashier']);

    Sentinel::setTeam($this->team(2));
    expect($user->hasRole('owner'))->toBeFalse()
        ->and(fn () => $user->assignRole($teamRole))->toThrow(SentinelException::class)
        ->and(fn () => $user->assignRole('cashier'))->toThrow(SentinelException::class);

    $user->assignRole($global);
    expect($user->hasPermission('sale.approve'))->toBeTrue();
});

it('reaches holders in every team when a global role changes', function (): void {
    $owner = $this->role('owner', ['sale.approve'], ['team_id' => null]);
    $alice = $this->user();
    $bob = $this->user();
    Sentinel::withTeam($this->team(1), fn () => $alice->assignRole($owner));
    Sentinel::withTeam($this->team(2), fn () => $bob->assignRole($owner));

    $owner->givePermission('sale.confirm');

    expect(Sentinel::withTeam($this->team(1), fn () => $alice->hasPermission('sale.confirm')))->toBeTrue()
        ->and(Sentinel::withTeam($this->team(2), fn () => $bob->hasPermission('sale.confirm')))->toBeTrue();

    $owner->update(['is_active' => false]);

    expect(Sentinel::withTeam($this->team(2), fn () => $bob->hasPermission('sale.approve')))->toBeFalse();
});

it('throws on checks, writes and query scopes without a current team', function (): void {
    $user = $this->user();

    expect(fn () => $user->hasPermission('sale.approve'))->toThrow(SentinelException::class)
        ->and(fn () => $user->hasRole('owner'))->toThrow(SentinelException::class)
        ->and(fn () => $user->givePermission('sale.approve'))->toThrow(SentinelException::class)
        ->and(fn () => User::withPermission('sale.approve')->get())->toThrow(SentinelException::class);
});

it('requires an explicit team key on a new role', function (): void {
    Sentinel::setTeam($this->team(1));

    expect(fn () => Role::create(['name' => 'seller']))->toThrow(SentinelException::class)
        ->and(Role::create(['name' => 'seller', 'team_id' => null])->isGlobal())->toBeTrue();
});

it('refuses two global roles with the same name and scope', function (): void {
    $this->role('owner', [], ['team_id' => null]);

    expect(function (): void {
        $this->role('owner', [], ['team_id' => null]);
    })->toThrow(QueryException::class)
        ->and($this->role('owner', [], ['team_id' => null, 'scope' => 'customer'])->exists)->toBeTrue();
});

it('refuses a team role named like a global role, and the reverse', function (): void {
    $this->role('owner', [], ['team_id' => null]);
    $this->role('cashier', [], ['team_id' => $this->team(1)]);
    $other = $this->role('clerk', [], ['team_id' => $this->team(1)]);

    expect(function (): void {
        $this->role('owner', [], ['team_id' => $this->team(1)]);
    })->toThrow(SentinelException::class)
        ->and(function (): void {
            $this->role('cashier', [], ['team_id' => null]);
        })->toThrow(SentinelException::class)
        ->and(fn () => $other->update(['name' => 'owner']))->toThrow(SentinelException::class)
        ->and($this->role('cashier', [], ['team_id' => $this->team(2)])->exists)->toBeTrue();
});

it('filters query scopes by team', function (): void {
    $owner = $this->role('owner', ['sale.approve'], ['team_id' => null]);
    $alice = $this->user();
    $bob = $this->user();
    Sentinel::withTeam($this->team(1), fn () => $alice->assignRole($owner));
    Sentinel::withTeam($this->team(2), fn () => $bob->assignRole($owner));

    Sentinel::setTeam($this->team(1));

    expect(User::withRole('owner')->pluck('id')->all())->toBe([$alice->id])
        ->and(User::withPermission('sale.approve')->pluck('id')->all())->toBe([$alice->id])
        ->and(User::withoutRole('owner')->pluck('id')->all())->toBe([$bob->id]);
});
