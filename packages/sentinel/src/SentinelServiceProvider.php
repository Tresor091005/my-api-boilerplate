<?php

declare(strict_types=1);

namespace Lahatre\Sentinel;

use Illuminate\Support\ServiceProvider;

final class SentinelServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/sentinel.php', 'sentinel');

        $this->app->scoped(Context::class);
        $this->app->scoped(PermissionMemo::class);
        $this->app->singleton(Sentinel::class);
    }

    public function boot(): void
    {
        $this->loadTranslationsFrom(__DIR__.'/../resources/lang', 'sentinel');
        $this->publishes([__DIR__.'/../config/sentinel.php' => config_path('sentinel.php')], 'sentinel-config');
        $this->publishesMigrations([__DIR__.'/../database/migrations' => database_path('migrations')], 'sentinel-migrations');
    }
}
