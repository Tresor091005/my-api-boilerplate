<?php

declare(strict_types=1);

use App\Doctor\Diagnostics\CodeCachesMatchCode;
use App\Doctor\Diagnostics\EnvironmentFileMatchesExample;
use App\Doctor\Diagnostics\HorizonIsRunning;
use App\Doctor\Diagnostics\LogsFitTheEnvironment;
use App\Doctor\Diagnostics\MailTransportAnswers;
use App\Doctor\Diagnostics\NightwatchIsActiveInProduction;
use App\Doctor\Diagnostics\QueueIsAsynchronousInProduction;
use App\Doctor\Diagnostics\ReverbIsReachable;
use App\Doctor\Diagnostics\S3ConfigurationIsComplete;
use App\Doctor\Diagnostics\SchedulerIsRunning;
use App\Doctor\Diagnostics\TelescopeIsOffInProduction;
use App\Doctor\SchedulerHeartbeat;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Lahatre\ResponseSelection\Declaration\ResponseDeclarationRegistry;
use Lahatre\Shared\Registries\MorphMapRegistry;
use Laravel\Doctor\Diagnostics\QueueConnectionIsAsynchronous;
use Laravel\Doctor\Diagnostics\ScheduledTasksRequireScheduler;
use Laravel\Doctor\Facades\Doctor;
use Laravel\Doctor\Results\Status;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;

uses(RefreshDatabase::class);

it('registers the application diagnostics', function (): void {
    expect(Doctor::registered())
        ->toContain(CodeCachesMatchCode::class)
        ->toContain(EnvironmentFileMatchesExample::class)
        ->toContain(HorizonIsRunning::class)
        ->toContain(QueueIsAsynchronousInProduction::class)
        ->toContain(ReverbIsReachable::class)
        ->toContain(SchedulerIsRunning::class)
        ->toContain(MailTransportAnswers::class)
        ->toContain(LogsFitTheEnvironment::class)
        ->toContain(NightwatchIsActiveInProduction::class)
        ->toContain(S3ConfigurationIsComplete::class)
        ->toContain(TelescopeIsOffInProduction::class);

    expect(config('doctor.except'))
        ->toContain(QueueConnectionIsAsynchronous::class)
        ->toContain(ScheduledTasksRequireScheduler::class);
});

/**
 * Run the callback with an empty temporary bootstrap directory, then restore the real one.
 */
function withTemporaryBootstrapCache(Closure $callback): void
{
    $original = app()->bootstrapPath();
    $directory = sys_get_temp_dir().'/doctor-bootstrap-'.uniqid();
    File::makeDirectory($directory.'/cache', 0755, true);
    app()->useBootstrapPath($directory);

    try {
        $callback($directory.'/cache');
    } finally {
        app()->useBootstrapPath($original);
        File::deleteDirectory($directory);
    }
}

it('skips the code caches check when no cache file exists locally', function (): void {
    withTemporaryBootstrapCache(function (): void {
        expect(app(CodeCachesMatchCode::class)->check()->status)->toBe(Status::Skip);
    });
});

it('fails when a code cache file is stale and names the command', function (): void {
    withTemporaryBootstrapCache(function (string $cache): void {
        File::put("{$cache}/morph-map.php", '<?php return [];'.PHP_EOL);
        $result = app(CodeCachesMatchCode::class)->check();

        expect($result->status)->toBe(Status::Fail)
            ->and($result->code)->toBe('code-caches-match-code.outdated')
            ->and($result->summary)->toContain('morph-map.php')->toContain('morph-map:cache');
    });
});

it('passes when the code cache files equal a fresh build', function (): void {
    withTemporaryBootstrapCache(function (string $cache): void {
        File::put("{$cache}/morph-map.php", '<?php return '.var_export(app(MorphMapRegistry::class)->build(), true).';');
        File::put("{$cache}/response-declarations.php", '<?php return '.var_export(app(ResponseDeclarationRegistry::class)->build(), true).';');

        expect(app(CodeCachesMatchCode::class)->check()->status)->toBe(Status::Pass);
    });
});

it('ignores a stale response declarations cache outside production, where the app never reads it', function (): void {
    withTemporaryBootstrapCache(function (string $cache): void {
        File::put("{$cache}/morph-map.php", '<?php return '.var_export(app(MorphMapRegistry::class)->build(), true).';');
        File::put("{$cache}/response-declarations.php", '<?php return [];'.PHP_EOL);

        expect(app(CodeCachesMatchCode::class)->check()->status)->toBe(Status::Pass);
    });
});

it('fails in production when a code cache file is missing', function (): void {
    app()['env'] = 'production';
    config(['app.env' => 'production']);

    withTemporaryBootstrapCache(function (): void {
        $result = app(CodeCachesMatchCode::class)->check();

        expect($result->status)->toBe(Status::Fail)
            ->and($result->summary)->toContain('is missing')->toContain('response-declarations:cache');
    });
});

/**
 * Replace Horizon's Redis repository with one that reports the given master supervisors.
 *
 * @param  list<object>  $masters
 */
function fakeHorizonMasters(array $masters): void
{
    // Horizon's master supervisors only exist while the Horizon process runs, so the repository is mocked.
    $repository = Mockery::mock(MasterSupervisorRepository::class);
    $repository->shouldReceive('all')->andReturn($masters);
    app()->instance(MasterSupervisorRepository::class, $repository);
}

it('skips the Horizon check when the queue is not Redis', function (): void {
    config(['queue.default' => 'sync']);

    expect(app(HorizonIsRunning::class)->check()->status)->toBe(Status::Skip);
});

it('fails when no Horizon master supervisor reports', function (): void {
    config(['queue.default' => 'redis']);
    fakeHorizonMasters([]);

    $result = app(HorizonIsRunning::class)->check();

    expect($result->status)->toBe(Status::Fail)
        ->and($result->code)->toBe('horizon-is-running.absent');
});

it('warns when every Horizon master supervisor is paused', function (): void {
    config(['queue.default' => 'redis']);
    fakeHorizonMasters([(object) ['status' => 'paused']]);

    expect(app(HorizonIsRunning::class)->check()->status)->toBe(Status::Warn);
});

it('passes when a Horizon master supervisor is running', function (): void {
    config(['queue.default' => 'redis']);
    fakeHorizonMasters([(object) ['status' => 'paused'], (object) ['status' => 'running']]);

    expect(app(HorizonIsRunning::class)->check()->status)->toBe(Status::Pass);
});

it('fails when the scheduler never wrote its heartbeat', function (): void {
    Cache::forget(SchedulerHeartbeat::CACHE_KEY);

    $result = app(SchedulerIsRunning::class)->check();

    expect($result->status)->toBe(Status::Fail)
        ->and($result->code)->toBe('scheduler-is-running.absent');
});

it('fails when the scheduler heartbeat is older than three minutes', function (): void {
    Cache::forever(SchedulerHeartbeat::CACHE_KEY, now()->subMinutes(4)->getTimestamp());

    $result = app(SchedulerIsRunning::class)->check();

    expect($result->status)->toBe(Status::Fail)
        ->and($result->code)->toBe('scheduler-is-running.stale');
});

it('passes when the scheduled heartbeat task ran a minute ago', function (): void {
    Cache::forever(SchedulerHeartbeat::CACHE_KEY, now()->subMinute()->getTimestamp());

    expect(app(SchedulerIsRunning::class)->check()->status)->toBe(Status::Pass);
});

it('writes the heartbeat when the scheduled task runs', function (): void {
    Cache::forget(SchedulerHeartbeat::CACHE_KEY);

    app(SchedulerHeartbeat::class)();

    expect(SchedulerHeartbeat::ageInSeconds())->toBe(0);
});

it('schedules the heartbeat every minute', function (): void {
    $event = collect(app(Schedule::class)->events())->first(fn ($event): bool => $event->description === 'doctor-scheduler-heartbeat');

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('* * * * *');
});

it('skips the Reverb check when broadcasting is not Reverb', function (): void {
    config(['broadcasting.default' => 'null']);

    expect(app(ReverbIsReachable::class)->check()->status)->toBe(Status::Skip);
});

it('fails when the application cannot connect to Reverb', function (): void {
    config([
        'broadcasting.default'                         => 'reverb',
        'broadcasting.connections.reverb.options.host' => '127.0.0.1',
        'broadcasting.connections.reverb.options.port' => 1,
    ]);

    $result = app(ReverbIsReachable::class)->check();

    expect($result->status)->toBe(Status::Fail)
        ->and($result->code)->toBe('reverb-is-reachable.unreachable');
});

it('passes locally when the Reverb port accepts a connection', function (): void {
    $server = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) parse_url((string) stream_socket_get_name($server, false), PHP_URL_PORT);
    config([
        'broadcasting.default'                         => 'reverb',
        'broadcasting.connections.reverb.options.host' => '127.0.0.1',
        'broadcasting.connections.reverb.options.port' => $port,
    ]);

    $result = app(ReverbIsReachable::class)->check();
    fclose($server);

    expect($result->status)->toBe(Status::Pass);
});

it('fails in production when the public Reverb address does not answer', function (): void {
    $server = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) parse_url((string) stream_socket_get_name($server, false), PHP_URL_PORT);
    app()['env'] = 'production';
    config([
        'broadcasting.default'                         => 'reverb',
        'broadcasting.connections.reverb.options.host' => '127.0.0.1',
        'broadcasting.connections.reverb.options.port' => $port,
        'frontend.reverb'                              => ['host' => 'ws.example.test', 'port' => 443, 'scheme' => 'https'],
    ]);
    Http::fake(fn () => throw new ConnectionException('refused'));

    $result = app(ReverbIsReachable::class)->check();
    fclose($server);

    expect($result->status)->toBe(Status::Fail)
        ->and($result->code)->toBe('reverb-is-reachable.public-unreachable');
});

it('passes in production when the public Reverb address answers with any status', function (): void {
    $server = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) parse_url((string) stream_socket_get_name($server, false), PHP_URL_PORT);
    app()['env'] = 'production';
    config([
        'broadcasting.default'                         => 'reverb',
        'broadcasting.connections.reverb.options.host' => '127.0.0.1',
        'broadcasting.connections.reverb.options.port' => $port,
        'frontend.reverb'                              => ['host' => 'ws.example.test', 'port' => 443, 'scheme' => 'https'],
    ]);
    Http::fake(['*' => Http::response('', 404)]);

    $result = app(ReverbIsReachable::class)->check();
    fclose($server);

    expect($result->status)->toBe(Status::Pass);
    Http::assertSent(fn ($request): bool => str_starts_with($request->url(), 'https://ws.example.test'));
});

it('warns when the queue is synchronous in production', function (): void {
    app()['env'] = 'production';
    config(['queue.default' => 'sync']);

    expect(app(QueueIsAsynchronousInProduction::class)->check()->status)->toBe(Status::Warn);
});

it('passes when the queue is synchronous locally or asynchronous in production', function (): void {
    config(['queue.default' => 'sync']);
    expect(app(QueueIsAsynchronousInProduction::class)->check()->status)->toBe(Status::Pass);

    app()['env'] = 'production';
    config(['queue.default' => 'redis']);
    expect(app(QueueIsAsynchronousInProduction::class)->check()->status)->toBe(Status::Pass);
});

/**
 * Open a local TCP server and return it with its port.
 *
 * @return array{0: resource, 1: int}
 */
function openLocalServer(): array
{
    $server = stream_socket_server('tcp://127.0.0.1:0');

    return [$server, (int) parse_url((string) stream_socket_get_name($server, false), PHP_URL_PORT)];
}

it('fails in production when the mailer does not deliver mail', function (): void {
    app()['env'] = 'production';
    config(['mail.default' => 'log']);

    $result = app(MailTransportAnswers::class)->check();

    expect($result->status)->toBe(Status::Fail)
        ->and($result->code)->toBe('mail-transport-answers.no-real-mailer');
});

it('passes locally when the mailer is log or array', function (): void {
    config(['mail.default' => 'array']);

    expect(app(MailTransportAnswers::class)->check()->status)->toBe(Status::Pass);
});

it('fails when the SMTP server does not accept a connection', function (): void {
    config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => '127.0.0.1', 'mail.mailers.smtp.port' => 1, 'mail.mailers.smtp.url' => null]);

    $result = app(MailTransportAnswers::class)->check();

    expect($result->status)->toBe(Status::Fail)
        ->and($result->code)->toBe('mail-transport-answers.unreachable');
});

it('passes when the SMTP server accepts a connection', function (): void {
    [$server, $port] = openLocalServer();
    config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => '127.0.0.1', 'mail.mailers.smtp.port' => $port, 'mail.mailers.smtp.url' => null]);

    $result = app(MailTransportAnswers::class)->check();
    fclose($server);

    expect($result->status)->toBe(Status::Pass);
});

it('only notices that other mail transports are checked by configuration', function (): void {
    config(['mail.default' => 'postmark']);

    $result = app(MailTransportAnswers::class)->check();

    expect($result->status)->toBe(Status::Notice)
        ->and($result->code)->toBe('mail-transport-answers.configuration-only');
});

it('fails when the S3 configuration is only partly set and lists the empty values', function (): void {
    config([
        'filesystems.disks.s3.key'    => 'key',
        'filesystems.disks.s3.secret' => '',
        'filesystems.disks.s3.region' => 'eu-west-1',
        'filesystems.disks.s3.bucket' => null,
    ]);

    $result = app(S3ConfigurationIsComplete::class)->check();

    expect($result->status)->toBe(Status::Fail)
        ->and($result->code)->toBe('s3-configuration-is-complete.half-configured')
        ->and($result->summary)->toContain('AWS_SECRET_ACCESS_KEY')->toContain('AWS_BUCKET')->not->toContain('AWS_ACCESS_KEY_ID');
});

it('fails in production when Telescope is enabled and passes when it is off', function (): void {
    app()['env'] = 'production';
    config(['telescope.enabled' => true]);

    $result = app(TelescopeIsOffInProduction::class)->check();
    expect($result->status)->toBe(Status::Fail)
        ->and($result->code)->toBe('telescope-is-off-in-production.enabled');

    config(['telescope.enabled' => false]);
    expect(app(TelescopeIsOffInProduction::class)->check()->status)->toBe(Status::Pass);
});

it('passes locally even when Telescope is enabled', function (): void {
    config(['telescope.enabled' => true]);

    expect(app(TelescopeIsOffInProduction::class)->check()->status)->toBe(Status::Pass);
});

it('fails in production when a log file channel or the debug level is used', function (): void {
    app()['env'] = 'production';
    config(['logging.default' => 'stack', 'logging.channels.stack.channels' => ['stderr', 'daily'], 'logging.channels.stderr.level' => 'info']);

    $result = app(LogsFitTheEnvironment::class)->check();
    expect($result->status)->toBe(Status::Fail)
        ->and($result->code)->toBe('logs-fit-the-environment.unfit')
        ->and($result->summary)->toContain('[daily]')->not->toContain('[stderr]');

    config(['logging.default' => 'stderr', 'logging.channels.stderr.level' => 'debug']);
    expect(app(LogsFitTheEnvironment::class)->check()->summary)->toContain('[stderr] logs at debug level');
});

it('passes in production on stderr at info level, and warns when deprecations are logged', function (): void {
    app()['env'] = 'production';
    config(['logging.default' => 'stderr', 'logging.channels.stderr.level' => 'info', 'logging.deprecations.channel' => 'null']);

    expect(app(LogsFitTheEnvironment::class)->check()->status)->toBe(Status::Pass);

    config(['logging.deprecations.channel' => 'stderr']);
    expect(app(LogsFitTheEnvironment::class)->check()->status)->toBe(Status::Warn);
});

it('passes locally with the file and debug log setup', function (): void {
    config(['logging.default' => 'single', 'logging.channels.single.level' => 'debug']);

    expect(app(LogsFitTheEnvironment::class)->check()->status)->toBe(Status::Pass);
});

it('fails in production when Nightwatch is disabled or has no token', function (): void {
    app()['env'] = 'production';
    config(['nightwatch.enabled' => false, 'nightwatch.token' => 'token']);

    expect(app(NightwatchIsActiveInProduction::class)->check()->code)->toBe('nightwatch-is-active-in-production.disabled');

    config(['nightwatch.enabled' => true, 'nightwatch.token' => '']);
    expect(app(NightwatchIsActiveInProduction::class)->check()->code)->toBe('nightwatch-is-active-in-production.no-token');
});

it('fails in production when the Nightwatch agent does not answer and passes when it does', function (): void {
    app()['env'] = 'production';
    config(['nightwatch.enabled' => true, 'nightwatch.token' => 'token', 'nightwatch.ingest.uri' => '127.0.0.1:1']);

    expect(app(NightwatchIsActiveInProduction::class)->check()->code)->toBe('nightwatch-is-active-in-production.agent-unreachable');

    [$server, $port] = openLocalServer();
    config(['nightwatch.ingest.uri' => "127.0.0.1:{$port}"]);
    $result = app(NightwatchIsActiveInProduction::class)->check();
    fclose($server);

    expect($result->status)->toBe(Status::Pass);
});

it('skips Nightwatch locally', function (): void {
    config(['nightwatch.enabled' => false]);

    expect(app(NightwatchIsActiveInProduction::class)->check()->status)->toBe(Status::Skip);
});

/**
 * Run the callback with a temporary base path holding .env.example and .env, then restore the real one.
 */
function withEnvironmentFiles(string $example, string $environment, Closure $callback): void
{
    $original = app()->basePath();
    $directory = sys_get_temp_dir().'/doctor-env-'.uniqid();
    File::makeDirectory($directory);
    File::put("{$directory}/.env.example", $example);
    File::put("{$directory}/.env", $environment);
    app()->setBasePath($directory);

    try {
        $callback();
    } finally {
        app()->setBasePath($original);
        File::deleteDirectory($directory);
    }
}

it('only notices empty environment values locally', function (): void {
    withEnvironmentFiles("A=1\nB=\n", "A=1\nB=\n", function (): void {
        $result = app(EnvironmentFileMatchesExample::class)->check();

        expect($result->status)->toBe(Status::Notice)
            ->and($result->code)->toBe('environment-file-matches-example.empty-values');
    });
});

it('still fails locally on a missing environment variable', function (): void {
    withEnvironmentFiles("A=1\nB=\n", "B=\n", function (): void {
        expect(app(EnvironmentFileMatchesExample::class)->check()->status)->toBe(Status::Fail);
    });
});

it('fails in production on an empty environment value', function (): void {
    app()['env'] = 'production';

    withEnvironmentFiles("A=1\nB=\n", "A=1\nB=\n", function (): void {
        expect(app(EnvironmentFileMatchesExample::class)->check()->status)->toBe(Status::Fail);
    });
});

it('passes when the environment matches the example', function (): void {
    withEnvironmentFiles("A=1\nB=2\n", "A=1\nB=3\n", function (): void {
        expect(app(EnvironmentFileMatchesExample::class)->check()->status)->toBe(Status::Pass);
    });
});
