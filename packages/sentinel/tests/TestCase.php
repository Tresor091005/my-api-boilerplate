<?php

declare(strict_types=1);

namespace Lahatre\Sentinel\Tests;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Lahatre\Sentinel\Models\Role;
use Lahatre\Sentinel\SentinelServiceProvider;
use Lahatre\Sentinel\Settings;
use Lahatre\Sentinel\Tests\Support\User;
use Orchestra\Testbench\TestCase as BaseTestCase;

/**
 * A bare Laravel application with the package only, on an in-memory SQLite database, or on the PostgreSQL or
 * MySQL database SENTINEL_TEST_DATABASE_URL names (emptied before each test). Teams start disabled; keys are
 * of the type SENTINEL_TEST_KEY_TYPE names (int by default), users included. migrateSentinel() rebuilds the
 * tables for other settings.
 */
abstract class TestCase extends BaseTestCase
{
    /** The application suite sets these static switches globally; the package tests start from Laravel's defaults. */
    protected function setUp(): void
    {
        Relation::requireMorphMap(false);
        Relation::morphMap([], false);
        Model::preventLazyLoading(false);

        parent::setUp();
    }

    protected function getPackageProviders($app): array
    {
        return [SentinelServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $url = getenv('SENTINEL_TEST_DATABASE_URL');
        $keyType = getenv('SENTINEL_TEST_KEY_TYPE');
        $app['config']->set('sentinel.key_type', is_string($keyType) && $keyType !== '' ? $keyType : 'int');
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', match (true) {
            is_string($url) && str_starts_with($url, 'pgsql') => ['driver' => 'pgsql', 'url' => $url, 'prefix' => '', 'charset' => 'utf8', 'search_path' => 'public'],
            is_string($url) && str_starts_with($url, 'mysql') => ['driver' => 'mysql', 'url' => $url, 'prefix' => '', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci'],
            default                                           => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
        });
    }

    protected function defineDatabaseMigrations(): void
    {
        Schema::dropAllTables();
        $this->createSubjectTables();
        $this->runSentinelMigration('up');
    }

    /**
     * Rebuilds the package tables under other settings, such as `['teams.enabled' => true]`.
     *
     * @param  array<string, mixed>  $settings  keys of config/sentinel.php, in dot notation
     */
    protected function migrateSentinel(array $settings): void
    {
        $this->runSentinelMigration('down');

        foreach ($settings as $key => $value) {
            config()->set("sentinel.{$key}", $value);
        }

        $this->runSentinelMigration('up');
    }

    /** @param list<string> $names */
    protected function permissions(array $names, ?string $scope = null): void
    {
        foreach ($names as $name) {
            Settings::permissionModel()::create(['name' => $name] + ($scope === null ? [] : ['scope' => $scope]));
        }
    }

    /**
     * @param  list<string>  $permissions
     * @param  array<string, mixed>  $attributes
     */
    protected function role(string $name, array $permissions = [], array $attributes = []): Role
    {
        $role = Settings::roleModel()::create(['name' => $name] + $attributes);

        if ($permissions !== []) {
            $role->givePermission($permissions);
        }

        return $role;
    }

    protected function user(): User
    {
        return User::create();
    }

    /** A team key of the configured key type, the same for the same number. */
    protected function team(int $number): int|string
    {
        return match (Settings::keyType()) {
            'int'  => $number,
            'uuid' => sprintf('00000000-0000-7000-8000-%012d', $number),
            'ulid' => sprintf('01jfhz%020d', $number),
        };
    }

    /** Number of queries the callback runs. */
    protected function countQueries(Closure $callback): int
    {
        $count = 0;
        DB::listen(function () use (&$count): void {
            $count++;
        });
        $callback();
        DB::flushQueryLog();

        return $count;
    }

    protected function inProduction(): void
    {
        $this->app['env'] = 'production';
    }

    /** @param 'up'|'down' $direction */
    private function runSentinelMigration(string $direction): void
    {
        $migration = require __DIR__.'/../database/migrations/create_sentinel_tables.php';
        assert($migration instanceof Migration && method_exists($migration, $direction));
        call_user_func([$migration, $direction]);
    }

    private function createSubjectTables(): void
    {
        Schema::create('users', function (Blueprint $table): void {
            match (Settings::keyType()) {
                'int'  => $table->id(),
                'uuid' => $table->uuid('id')->primary(),
                'ulid' => $table->ulid('id')->primary(),
            };
            $table->string('name')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('uuid_users', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->timestamps();
        });

        Schema::create('ulid_users', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->timestamps();
        });

        Schema::create('teams', function (Blueprint $table): void {
            $table->id();
        });
    }
}
