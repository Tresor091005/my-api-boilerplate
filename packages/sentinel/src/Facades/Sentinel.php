<?php

declare(strict_types=1);

namespace Lahatre\Sentinel\Facades;

use Illuminate\Support\Facades\Facade;

/**
 * @method static void setTeam(int|string|\Illuminate\Database\Eloquent\Model|null $team)
 * @method static int|string|null team()
 * @method static void useScope(string|\BackedEnum|null $scope)
 * @method static string scope()
 * @method static string|null runtimeScope()
 * @method static mixed withTeam(int|string|\Illuminate\Database\Eloquent\Model|null $team, \Closure $callback)
 * @method static mixed withScope(string|\BackedEnum|null $scope, \Closure $callback)
 * @method static void flush()
 * @method static int pruneExpired()
 *
 * @see \Lahatre\Sentinel\Sentinel
 */
final class Sentinel extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return \Lahatre\Sentinel\Sentinel::class;
    }
}
