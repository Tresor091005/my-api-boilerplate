<?php

declare(strict_types=1);

namespace Tests\Concerns;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\DatabaseMigrations;

/**
 * For tests that need real commits, such as concurrent connections. Unlike
 * `DatabaseMigrations`, which rolls the schema back after each test, it leaves
 * the database migrated and empty: the next tests of the same process, which
 * migrate only once, still find their tables.
 */
trait CommitsToTheDatabase
{
    use DatabaseMigrations;

    public function runDatabaseMigrations(): void
    {
        $this->migrateFresh();

        $this->beforeApplicationDestroyed(fn () => $this->migrateFresh());
    }

    private function migrateFresh(): void
    {
        $this->artisan('migrate:fresh', $this->migrateFreshUsing());
        $this->app[Kernel::class]->setArtisan(null);
    }
}
