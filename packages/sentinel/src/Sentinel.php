<?php

declare(strict_types=1);

namespace Lahatre\Sentinel;

use BackedEnum;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Date;

/**
 * Target of the Sentinel facade. Holds no state: context and memo are scoped services.
 */
final class Sentinel
{
    public function setTeam(int|string|Model|null $team): void
    {
        $this->context()->setTeam($team);
    }

    public function team(): int|string|null
    {
        return $this->context()->team();
    }

    public function useScope(string|BackedEnum|null $scope): void
    {
        $this->context()->useScope($scope);
    }

    /** The scope checks use now: the runtime scope, else the configured default. */
    public function scope(): string
    {
        return $this->context()->scope();
    }

    /** The scope set with useScope(), null when none is set. */
    public function runtimeScope(): ?string
    {
        return $this->context()->runtimeScope();
    }

    /**
     * Runs the callback with another team, then puts the previous one back, even when it throws.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $callback
     * @return TResult
     */
    public function withTeam(int|string|Model|null $team, Closure $callback): mixed
    {
        $context = $this->context();
        $previous = $context->team();

        try {
            $context->setTeam($team);

            return $callback();
        } finally {
            $context->setTeam($previous);
        }
    }

    /**
     * Runs the callback with another runtime scope, then puts the previous one back, even when it throws.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $callback
     * @return TResult
     */
    public function withScope(string|BackedEnum|null $scope, Closure $callback): mixed
    {
        $context = $this->context();
        $previous = $context->runtimeScope();

        try {
            $context->useScope($scope);

            return $callback();
        } finally {
            $context->useScope($previous);
        }
    }

    /** Forgets every memoized check. Needed after writing access rows outside the package. */
    public function flush(): void
    {
        app(PermissionMemo::class)->flush();
    }

    /** Deletes expired role assignments and direct permissions. */
    public function pruneExpired(): int
    {
        $now = Date::now();
        $deleted = 0;

        foreach (['model_has_roles', 'model_has_permissions'] as $table) {
            $deleted += PermissionQuery::table($table)->where('expires_at', '<=', $now)->delete();
        }

        $this->flush();

        return $deleted;
    }

    private function context(): Context
    {
        return app(Context::class);
    }
}
