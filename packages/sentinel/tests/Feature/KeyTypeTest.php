<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use Lahatre\Sentinel\Exceptions\SentinelException;
use Lahatre\Sentinel\Facades\Sentinel;
use Lahatre\Sentinel\Models\Role;
use Lahatre\Sentinel\Tests\Support\HasUuidsRole;
use Lahatre\Sentinel\Tests\Support\UlidUser;
use Lahatre\Sentinel\Tests\Support\UuidUser;

dataset('string keys', [
    'uuid' => ['uuid', UuidUser::class, '00000000-0000-0000-0000-0000000000a1'],
    'ulid' => ['ulid', UlidUser::class, '01jfhz0000000000000000000a'],
]);

it('works with string keys and teams', function (string $keyType, string $userClass, string $teamId): void {
    $this->migrateSentinel(['key_type' => $keyType, 'teams.enabled' => true]);
    $this->permissions(['sale.approve']);
    $owner = $this->role('owner', ['sale.approve'], ['team_id' => null]);
    $user = $userClass::create();

    Sentinel::setTeam($teamId);
    $user->assignRole($owner->id);

    expect($owner->id)->toBeString()
        ->and($user->hasPermission('sale.approve'))->toBeTrue()
        ->and($user->hasRole($owner->id))->toBeTrue()
        ->and($userClass::withRole('owner')->pluck('id')->all())->toBe([$user->id])
        ->and(function (): void {
            $this->role('owner', [], ['team_id' => null]);
        })->toThrow(QueryException::class);
})->with('string keys');

it('rejects an unsupported key type', function (): void {
    config()->set('sentinel.key_type', 'bigint');

    expect(fn () => Role::create(['name' => 'x']))->toThrow(SentinelException::class);
});

it('reads a string as an id only when it has the shape of a uuid or ulid key', function (): void {
    $seller = $this->role('seller');
    $namedLikeAKey = $this->role((string) $seller->id);
    $user = $this->user();

    $user->assignRole((string) $seller->id);

    expect($user->roleNames())->toBe([config('sentinel.key_type') === 'int' ? $namedLikeAKey->name : 'seller'])
        ->and($user->hasRole($seller->id))->toBe(config('sentinel.key_type') !== 'int')
        ->and($user->hasRole('seller'))->toBe(config('sentinel.key_type') !== 'int');
});

it('lets an application role use HasUuids', function (): void {
    $this->migrateSentinel(['key_type' => 'uuid', 'models.role' => HasUuidsRole::class]);
    $this->permissions(['sale.approve']);

    $role = $this->role('seller', ['sale.approve']);

    expect($role)->toBeInstanceOf(HasUuidsRole::class)
        ->and(Str::isUuid($role->id))->toBeTrue()
        ->and($role->hasPermission('sale.approve'))->toBeTrue();
});
