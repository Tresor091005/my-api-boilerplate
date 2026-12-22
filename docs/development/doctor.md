# Doctor diagnostics

`php artisan doctor --format=cli --no-interaction`, run in the `app`
container, checks the whole backend: the application, the services beside it
(Horizon, scheduler, Reverb, Nightwatch agent), external services, storage,
and the catalogs and caches the code depends on. A failed diagnostic makes the
command exit with a nonzero status. Doctor reports; it does not repair.

"Production" below means Doctor's production mode: `APP_ENV` `production` or
`staging` (`config/doctor.php`).

## Where a diagnostic lives

- A diagnostic about one module's own setup lives in
  `app-modules/<module>/src/Diagnostics/` and the module's ServiceProvider
  registers it in `boot()` with `Doctor::diagnostics([...])`.
- What belongs to no module lives in `app/Doctor/Diagnostics/` and is
  registered in `AppServiceProvider`.

See `.ai/rules/module-architecture.md` for the rule.

## What is checked

Besides Laravel Doctor's own diagnostics (PHP, Composer, configuration,
database, migrations, cache, Redis, queue, session, default disk, debug mode,
`composer audit`):

### Application (`app/Doctor`)

| Diagnostic | Checks |
| --- | --- |
| `EnvironmentFileMatchesExample` | `.env` has the variables of `.env.example`. Locally an empty value is only a notice. |
| `CodeCachesMatchCode` | `bootstrap/cache/morph-map.php` and, in production, `response-declarations.php` match a fresh build; in production they must exist. |
| `HorizonIsRunning` | A Horizon master supervisor reports in Redis. |
| `SchedulerIsRunning` | The scheduler wrote its heartbeat (`SchedulerHeartbeat`, every minute) less than 3 minutes ago. |
| `ReverbIsReachable` | The app can connect to Reverb; in production, the public address in `VITE_REVERB_*` answers. |
| `QueueIsAsynchronousInProduction` | The queue is not `sync` in production. |
| `MailTransportAnswers` | The SMTP server accepts connections; `log` and `array` mailers fail in production. |
| `S3ConfigurationIsComplete` | When the AWS key, secret or bucket is set, all S3 values are set. |
| `TelescopeIsOffInProduction` | Telescope is disabled in production. |
| `LogsFitTheEnvironment` | In production: no file channel, no `debug` level, deprecations off. |
| `NightwatchIsActiveInProduction` | In production: Nightwatch enabled, token set, agent reachable. |

### Modules

| Module | Diagnostic | Checks |
| --- | --- | --- |
| iam | `PermissionCatalogIsSynced` | The permissions in the database are exactly those the policies declare (none missing, none left over); the Administrator role holds them all. |
| iam | `GoogleSignInIsConfigured` | The Google client id is set (required in production). |
| iam | `GeoipDatabaseIsAvailable` | The GeoIP city database is present and readable. |
| billing | `BillingFeatureGrantsMatchCode` | Plans grant only features the code declares. |
| billing | `BillingIsUsable` | A published trial plan exists and a plan is on sale; entitlements are enforced in production. |
| import-export | `DuckDbIsUsable` | DuckDB and its Excel extension write and read a file, with the limits imports use. |
| library | `LibraryDiskAnswers` | The library disk answers when it is not the default disk. |

## Fixing what it reports

Each failure prints its remediation. The usual ones:

- Permissions missing or left over: `php artisan morph-map:cache` then
  `php artisan permissions:discover`.
- Stale code cache: `php artisan optimize`.
- Scheduler heartbeat missing: restart the `scheduler` service and wait a
  minute.
