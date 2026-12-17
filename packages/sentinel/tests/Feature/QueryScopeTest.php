<?php

declare(strict_types=1);

use Lahatre\Sentinel\Exceptions\UnknownPermission;
use Lahatre\Sentinel\Tests\Support\User;

beforeEach(function (): void {
    $this->permissions(['sale.approve', 'sale.confirm']);
    $this->seller = $this->role('seller', ['sale.confirm']);
    $this->direct = $this->user();
    $this->direct->givePermission('sale.approve');
    $this->viaRole = $this->user();
    $this->viaRole->assignRole($this->seller);
    $this->nobody = $this->user();
});

it('selects subjects with or without a role', function (): void {
    expect(User::withRole('seller')->pluck('id')->all())->toBe([$this->viaRole->id])
        ->and(User::withoutRole($this->seller)->pluck('id')->all())->toEqualCanonicalizing([$this->direct->id, $this->nobody->id]);
});

it('selects subjects with or without a permission, direct or through a role', function (): void {
    $this->seller->givePermission('sale.approve');

    expect(User::withPermission('sale.approve')->pluck('id')->all())->toEqualCanonicalizing([$this->direct->id, $this->viaRole->id])
        ->and(User::withoutPermission('sale.approve')->pluck('id')->all())->toBe([$this->nobody->id])
        ->and(User::withPermission('sale.confirm')->pluck('id')->all())->toBe([$this->viaRole->id]);
});

it('leaves out inactive roles', function (): void {
    $this->seller->update(['is_active' => false]);

    expect(User::withRole('seller')->count())->toBe(0)
        ->and(User::withPermission('sale.confirm')->count())->toBe(0);
});

it('follows the check rule on unknown names', function (): void {
    expect(fn () => User::withPermission('sale.aprove')->get())->toThrow(UnknownPermission::class);

    $this->inProduction();

    expect(User::withPermission('sale.aprove')->count())->toBe(0);
});
