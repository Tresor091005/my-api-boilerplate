<?php

declare(strict_types=1);

use Lahatre\Sentinel\Context;
use Lahatre\Sentinel\Exceptions\SentinelException;
use Lahatre\Sentinel\Facades\Sentinel;

it('throws when a team is set while teams are disabled', function (): void {
    Sentinel::setTeam(null);

    expect(fn () => Sentinel::setTeam(1))->toThrow(SentinelException::class);
});

it('resolves the scope from runtime, then config, then default', function (): void {
    expect(Sentinel::scope())->toBe('default');

    config()->set('sentinel.default_scope', 'staff');
    expect(Sentinel::scope())->toBe('staff');

    config()->set('sentinel.default_scope', null);
    expect(Sentinel::scope())->toBe('default');

    Sentinel::useScope('customer');
    expect(Sentinel::scope())->toBe('customer')
        ->and(Sentinel::runtimeScope())->toBe('customer');
});

it('holds two separate sets for the same subject under two scopes', function (): void {
    $this->permissions(['sale.approve']);
    $this->permissions(['sale.approve'], 'customer');
    $user = $this->user();
    $user->givePermission('sale.approve');

    expect(Sentinel::withScope('customer', fn () => $user->hasPermission('sale.approve')))->toBeFalse()
        ->and($user->hasPermission('sale.approve'))->toBeTrue();
});

it('puts the previous context back after withTeam and withScope, also when the callback throws', function (): void {
    $this->migrateSentinel(['teams.enabled' => true]);
    Sentinel::setTeam($this->team(1));
    Sentinel::useScope('staff');

    expect(Sentinel::withTeam($this->team(2), fn (): array => [Sentinel::team(), Sentinel::scope()]))->toBe([$this->team(2), 'staff'])
        ->and(Sentinel::withScope('customer', fn (): array => [Sentinel::team(), Sentinel::scope()]))->toBe([$this->team(1), 'customer'])
        ->and(Sentinel::withTeam(null, fn () => Sentinel::team()))->toBeNull()
        ->and(fn () => Sentinel::withTeam($this->team(3), fn () => Sentinel::withScope('x', fn () => throw new RuntimeException('boom'))))->toThrow(RuntimeException::class)
        ->and([Sentinel::team(), Sentinel::scope()])->toBe([$this->team(1), 'staff']);
});

it('starts every request and every job with an empty context', function (): void {
    $this->migrateSentinel(['teams.enabled' => true]);
    Sentinel::setTeam($this->team(1));
    Sentinel::useScope('customer');

    $this->app->forgetScopedInstances();

    expect(app(Context::class)->team())->toBeNull()
        ->and(Sentinel::runtimeScope())->toBeNull();
});
