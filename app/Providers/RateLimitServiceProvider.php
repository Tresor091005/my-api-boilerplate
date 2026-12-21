<?php

declare(strict_types=1);

namespace App\Providers;

use Illuminate\Cache\RateLimiter;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\ServiceProvider;

class RateLimitServiceProvider extends ServiceProvider
{
    /**
     * Register services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Declared once the limiter is built rather than at boot, so building it, and opening its
     * database store, waits for the first request: the parallel test runner switches the
     * connection to each worker's database after boot.
     */
    public function boot(): void
    {
        $this->callAfterResolving(RateLimiter::class, function (RateLimiter $limiter): void {
            $limiter->for('api', fn (Request $request) => Limit::perMinute(90)
                ->by($request->user()?->id ?: $request->ip()));

            $limiter->for('google-auth', fn (Request $request) => Limit::perMinute(20)
                ->by($request->ip()));

            $limiter->for('auth', fn (Request $request) => Limit::perMinute(5)
                ->by($request->ip()));
        });
    }
}
