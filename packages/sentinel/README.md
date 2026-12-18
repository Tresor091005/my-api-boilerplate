# Sentinel

`lahatre/sentinel` gives Laravel models roles and permissions, optionally per
team. It keeps the data model people know from spatie/laravel-permission and
changes how a check works, how context is held, and how scopes are declared.

## Why

- A check reads only the data of the subject being checked, never the data of
  other subjects or other teams.
- One SQL query per subject per request, whatever the number of checks.
- No persistent cache: results live in memory for one request or one job, so
  there is nothing to invalidate across processes.
- The context (team, scope) is reset for every request and every job by
  design. The package behaves the same under PHP-FPM, Octane and queue workers,
  with no listener to enable.
- As few settings as possible, each with a default that works.

Left out on purpose:

| Feature | Reason |
| --- | --- |
| `Gate::before` hook | It guesses that an ability name is a permission name and that the user holds permissions. Policies call the package themselves. |
| Persistent cache (Redis, file…) | A check is one indexed query. A cache adds invalidation risk for about 1 ms. |
| Wildcards (`catalog_product.*`) | They turn a set lookup into pattern matching. |
| Negative permissions | Not wanted. |
| Auth guards | Replaced by scopes. |
| Middleware, Blade directives, Artisan commands, events | Not needed yet; they can be added without changing the core. |

## Vocabulary

- **Subject**: the model that holds roles and permissions (a user, a member…).
  It uses the `HasRoles` trait.
- **Permission**: a name such as `catalog_product.update`, in one scope.
- **Role**: a named set of permissions, in one scope. With teams enabled, a
  role is either owned by one team or global.
- **Global role**: with teams enabled, a role owned by no team. Its definition
  (name, permissions, active flag) is shared by every team; each assignment of
  it still belongs to one team. With teams disabled every role is global.
- **Team**: an optional partition of assignments (an organization, a tenant).
- **Scope**: a namespace for permissions and roles. Two scopes never share a
  permission or a role.

## Installation

The package is a path repository of this application (`packages/*`), required
as `lahatre/sentinel`. The service provider and the `Sentinel` facade are
auto-discovered.

```bash
php artisan vendor:publish --tag=sentinel-config
php artisan vendor:publish --tag=sentinel-migrations
```

Set teams and key type in `config/sentinel.php` **before** migrating: the
migration reads them. Then add the trait to each subject model:

```php
use Lahatre\Sentinel\Traits\HasRoles;

class User extends Model
{
    use HasRoles;
}
```

## Configuration

`config/sentinel.php`, every key optional:

| Key | Default | Purpose |
| --- | --- | --- |
| `models.role` | `Lahatre\Sentinel\Models\Role` | replace with a subclass |
| `models.permission` | `Lahatre\Sentinel\Models\Permission` | replace with a subclass |
| `table_names.*` | `roles`, `permissions`, `role_has_permissions`, `model_has_roles`, `model_has_permissions` | rename tables |
| `teams.enabled` | `false` | turn teams on |
| `teams.foreign_key` | `team_id` | rename the team column |
| `key_type` | `int` | `int`, `uuid` or `ulid`: the type of every key column the migration creates (role and permission ids, `model_id`, `team_id`) |
| `default_scope` | `'default'` | scope when no runtime scope is set, and scope of roles and permissions created without one |

One key type covers everything, subjects and teams included: it must match the
application's own keys. An application whose subjects or teams use another key
type edits the published migration.

Column names are fixed: `role_id`, `permission_id`, `model_type` and
`model_id`. Only the team column can be renamed, since it points to a table of
the application.

There is no `string` key type: a role or a permission given as a free string
could be an id or a name, and the package generates those ids anyway.

## Tables

### `permissions`

| Column | Type | Notes |
| --- | --- | --- |
| `id` | key type | primary key |
| `name` | string | |
| `scope` | string | |
| timestamps | | |

Unique: `(scope, name)`, leaving soft-deleted rows out when soft deletes are on (see
[Soft-deleted roles and permissions](#soft-deleted-roles-and-permissions)).

### `roles`

| Column | Type | Notes |
| --- | --- | --- |
| `id` | key type | primary key |
| `team_id` | key type, nullable | only with teams; `null` means a global role |
| `name` | string | |
| `scope` | string | |
| `is_active` | boolean, default `true` | an inactive role grants nothing |
| timestamps | | |

Unique without teams: `(scope, name)`.

Unique with teams: `(scope, COALESCE(team_id, <empty key>), name)`. The empty
key is `0` for `int`, the nil UUID for `uuid` (PostgreSQL's native `uuid`
column refuses `''`) and `''` for `ulid`. The expression makes two global roles
with the same name collide, which a plain index would not do since `NULL`
values are distinct. Expression indexes work the same on PostgreSQL, MySQL 8
and SQLite.

A team role may not take the name of a global role of the same scope, and the
reverse. No index can express this; the package checks it when a role is
created or renamed, and throws. In one team, a role name therefore always
designates a single role.

### `role_has_permissions`

| Column | Notes |
| --- | --- |
| `role_id` | foreign key to `roles`, cascade on delete |
| `permission_id` | foreign key to `permissions`, cascade on delete |

Primary key: `(role_id, permission_id)`.

It is kept apart from `model_has_permissions` on purpose: it gets a real
foreign key to `roles` (a polymorphic column cannot), the team stays on the
role instead of being repeated on each row, and the lookup filters on one key.

### `model_has_roles` and `model_has_permissions`

| Column | Notes |
| --- | --- |
| `role_id` or `permission_id` | foreign key, cascade on delete |
| `model_type` | morph class of the subject (follows the morph map) |
| `model_id` | key of the subject |
| `team_id` | only with teams, not nullable: an assignment always belongs to one team |
| `expires_at` | nullable timestamp; `null` means it never ends |

Unique: `(team_id, role_id, model_type, model_id)`, without `team_id` when
teams are disabled. Index: `(model_type, model_id, team_id)` for the check
query.

`model_has_permissions` holds direct permissions: the exception for one
subject ("Paul may also approve"). Roles remain the normal way to grant.

### Rules between tables

- A role only holds permissions of its own scope.
- A subject is only given roles and permissions of its current scope.
- With teams, a subject in team T may be given a role owned by T or a global
  role, never a role owned by another team.
- An assignment row applies only in its exact team, including when the role is
  global.
- Changing a global role (its permissions, its active flag) changes what every
  holder may do, in every team. Who may change a global role is the
  application's policy, not the package's.
- An inactive role stays assigned but grants nothing, and role checks treat it
  as absent. Reactivating it restores everything at once.
- `role_has_permissions` has no end date: a role is a definition, and the time
  limit belongs to who holds it.

## Scope

A scope is a plain namespace, unrelated to authentication: the same model
logged in through `web` or `sanctum` has the same permissions.

There is always exactly one current scope, the first that applies of:

1. a scope set at runtime with `Sentinel::useScope('customer')`;
2. `config('sentinel.default_scope')`;
3. `'default'`.

Models declare nothing. The runtime scope applies to every subject checked
while it is set, whatever its model. An application with a single set of
permissions does nothing; one with another set for part of the app (customers
and staff, for example) calls `useScope()` once, usually in a middleware.

Creating a role or a permission never reads the runtime scope.

## Context

The current team and runtime scope live in `Lahatre\Sentinel\Context`, bound
with `$app->scoped()`: Laravel drops it at the start of every Octane request
and every queue job, so nothing leaks from one to the next.

```php
Sentinel::setTeam($organizationId);   // string|int|Model|null
Sentinel::team();                     // current team key or null

Sentinel::useScope('customer');
Sentinel::scope();                    // scope checks use: runtime scope, else config
Sentinel::runtimeScope();             // scope set with useScope(), or null

// Run a callback with another team or scope, then put back the previous
// value, even when the callback throws. `withTeam(null, ...)` means "no team".
Sentinel::withTeam($teamId, fn () => $member->assignRole($role));
Sentinel::withScope('customer', fn () => $user->hasPermission('order.create'));

// both at once: nest them
Sentinel::withTeam($teamId, fn () => Sentinel::withScope('customer', fn () => ...));
```

`withTeam()` and `withScope()` return what the callback returns, and each
changes only its own part of the context. `withTeam()` replaces the "save the
previous team, set the new one, restore it in `finally`" pattern, for example
when an organization is created and its owner gets a role in it while the
request runs in no team or another team.

With teams enabled, the context may hold no team (before the request has
resolved its organization, for example), but every check, every write on a
subject and every query scope then throws: an assignment always belongs to one
team. With teams disabled, the team is always `null` and `setTeam()` with a
value throws.

## Checking access

### On a subject

```php
$subject->hasPermission('catalog_product.update');           // bool
$subject->hasAnyPermission('sale.approve', 'sale.confirm');
$subject->hasAllPermissions('sale.approve', 'sale.confirm');
$subject->permissionNames();                                  // direct and through roles
$subject->directPermissionNames();
$subject->permissionNamesViaRoles();

$subject->hasRole('seller');                                  // name, id, enum or Role model
$subject->hasAnyRole('seller', 'manager');
$subject->hasAllRoles('seller', 'manager');
$subject->roleNames();
```

Permission names may be strings or backed enums.

### How a check runs

The package asks the subject what it may do, instead of asking the permission
who holds it.

1. It looks up the memo for `(subject morph class, subject key, scope, team)`.
2. On a miss, one query returns the permission names of the subject, joining
   two paths with `UNION ALL`: direct (`model_has_permissions` →
   `permissions`) and through roles (`model_has_roles` → `roles` →
   `role_has_permissions` → `permissions`). Both are filtered on the subject,
   the scope and the team; with teams the role must also be owned by the team
   or global. Inactive roles and already expired rows are left out.
3. Each row says which path it came from, so the memo keeps direct names and
   names through roles apart. The three name methods share that single query.
   For each name the memo keeps the latest end date among the rows that give
   it (`null` if one is permanent) and compares it with the current time on
   every check: an access that ends during a long job stops granting at that
   moment, without a new query.
4. The answer is a set lookup. Every later check of the same subject in the
   same request runs no query. Roles have their own memoized query, run only
   when a role check is made.

The current time is always Laravel's `now()`, never the database clock:
queries bind it as a parameter, and the memo compares with it. Checks, query
scopes and pruning follow the same rule, so `Carbon::setTestNow()` and
`travelTo()` control every expiry.

### Unknown names

A name missing from the subject's set is either "not granted" or "does not
exist" (a typo, a catalog not yet created).

- **Production**: the check returns `false`, with no extra query.
- **Elsewhere** (local, testing…): the package loads the permission catalog of
  the scope (one memoized query) and throws `UnknownPermission` when the name
  is not in it. A real refusal still returns `false`.

There is no setting: the rule follows `app()->isProduction()`. Application
tests must therefore create the whole permission catalog, not only the
permissions they give.

### On a role

```php
$role->hasPermission('sale.approve');
$role->hasAnyPermission('sale.approve', 'sale.confirm');
$role->hasAllPermissions('sale.approve', 'sale.confirm');
$role->permissionNames();
```

These describe the role's own permissions, active or not; whether the role
grants anything is decided on the subject side. A role uses its own `scope`
column, not the context, and its team plays no part. One query per role per
request, kept in the same memo. Unknown names follow the same rule.

### The memo

`Lahatre\Sentinel\PermissionMemo` keeps query results for one request or one
job; it is bound with `$app->scoped()` as well. Every write made through the
package (give, revoke, sync, assign, remove, role or permission saved or
deleted) clears it. Writes made outside the package in the same request must
call `Sentinel::flush()`.

## Creating roles and permissions

Creation never reads the context, so a seeder or a command gives the same
result whatever ran before it.

```php
Role::create(['name' => 'owner', 'team_id' => null]);                   // global role
Role::create(['name' => 'cashier', 'team_id' => $organizationId]);      // team role
Role::create(['name' => 'vip', 'team_id' => $organizationId, 'scope' => 'customer']);
Permission::create(['name' => 'order.create', 'scope' => 'customer']);
```

- `scope` is optional and defaults to `config('sentinel.default_scope')`
  (then `'default'`), never to the runtime scope.
- With teams enabled, `team_id` is required on a role, and `null` must be
  written to create a global role; a missing key throws, since a global role
  created by mistake would grant access in every team. With teams disabled,
  passing `team_id` throws.
- Permission names are identifiers of the code: lowercase segments of letters,
  digits and underscores joined by dots (`sale.approve`, `tax_tax.create`).
  Creating or renaming a permission with another name throws. Nothing is
  rewritten, so a typo surfaces instead of being fixed silently. Checks compare
  names exactly.
- Role names are free text, since organizations type them. Saving trims them
  and collapses inner runs of spaces; nothing else changes, case included.
  Uniqueness compares names as the database does: PostgreSQL and SQLite tell
  case apart, MySQL with a `_ci` collation ignores case and accents. An
  application that wants another rule, such as no two roles differing only by
  case, checks it in its own validation.
- Roles are turned off and on through `is_active`
  (`$role->update(['is_active' => false])`).

## Giving and removing access

On a subject:

```php
$subject->assignRole(...$roles);                              // permanent
$subject->assignRole([$role => $expiresAt, ...]);             // each its own end date
$subject->assignRoleUntil($expiresAt, ...$roles);             // all end at $expiresAt
$subject->removeRole(...$roles);
$subject->syncRoles(...$roles);

$subject->givePermission(...$permissions);                    // permanent
$subject->givePermission([$permission => $expiresAt, ...]);   // each its own end date
$subject->givePermissionUntil($expiresAt, ...$permissions);   // all end at $expiresAt
$subject->revokePermission(...$permissions);
$subject->syncPermissions(...$permissions);
```

On a role:

```php
$role->givePermission(...$permissions);
$role->revokePermission(...$permissions);
$role->syncPermissions(...$permissions);
```

### Accepted values

A name, an id, a backed enum, a model, or arrays and collections of them. An
int is an id; with `uuid` or `ulid` keys, a string shaped like a key is an id
too. Any other string, and an enum, is a name. In the map form of a give or a sync, PHP
turns a key such as `'0'` into the int `0`, so a name made of digits must be
synced in the list form or as a model.

### End dates

Every access given to a subject, role or direct permission, may end at a date
set when it is given. Once `expires_at` is past, the access grants nothing and
role checks treat the role as absent. The row stays until it is given again or
pruned.

- Giving an access that is already there replaces its end date: the last call
  wins. `assignRole()` and `givePermission()` make it permanent, the
  `…Until()` methods set the new date.
- `assignRole()` and `givePermission()` also take a map from value to date
  (`assignRole(['a' => $date, 'b' => null])`): every listed access, new or
  already there, gets exactly that end date, `null` meaning permanent. Unlike
  a sync, accesses not listed stay.
- The `…Until()` methods accept `null` as permanent, so a date that is
  optional in a form needs no branch.
- A date that is not in the future throws before any change, in every form.
- `syncRoles()` and `syncPermissions()` accept two forms:
  - a list (`syncRoles('a', 'b')`) adds and removes rows only; kept rows keep
    their end date, new rows are permanent;
  - a map from value to date (`syncRoles(['a' => $date, 'b' => null])`) gives
    every listed row, new or kept, exactly that end date, `null` meaning
    permanent.
- The `roles()` and `permissions()` relations expose `expires_at` on the pivot,
  for display.
- `Sentinel::pruneExpired()` deletes expired rows from both tables and returns
  their number. Schedule it for clean tables; nothing breaks without it.

### Rules

- Writes throw on bad input in every environment: unknown name, wrong scope,
  role owned by another team, value of an unsupported type. Only checks fall
  back to `false`.
- A sync validates every value before touching the table, so a bad value
  leaves the existing rows unchanged.
- Giving what is already there is a no-op, without an error or a duplicate
  row.
- The number of queries of a write does not grow with the number of values:
  one query resolves the values, one reads the current rows, then at most one
  insert, one delete, and one update per distinct end date.
- Writing to a subject or a role that is not saved yet waits until its first
  save. The pending writes belong to that instance only. Values are resolved,
  and the team read, at the time of the call.
- Deleting a subject removes its assignment rows; a soft delete keeps them.
  Deleting a role or a permission relies on the foreign keys.

### Soft-deleted roles and permissions

When the configured `Role` or `Permission` model uses `SoftDeletes`, the
migration adds its `deleted_at` column and the package treats a soft-deleted
row as gone: it grants nothing, it is left out of checks, names, query scopes
and the catalog, and giving it, by name, id or model, fails like an unknown
value. Its assignment rows stay, so restoring it brings everything back.

The unique indexes leave soft-deleted rows out, so a deleted name can be taken
again: they are partial (`WHERE deleted_at IS NULL`) on PostgreSQL and SQLite,
and compare `COALESCE(deleted_at, '1970-01-01 00:00:00')` on MySQL, which has
no partial index. The check between global and team role names ignores
deleted roles too. Use the soft-deleting model from the first migration: the
column and the indexes are created then.

## Query scopes

```php
User::withRole('seller')->get();
User::withoutRole('seller')->get();
User::withPermission('sale.approve')->get();     // direct or through a role
User::withoutPermission('sale.approve')->get();
```

They use the current scope and team and follow the rules of checks: inactive
roles and expired accesses do not count, and unknown values throw outside
production and are ignored in production. The `roles()` and `permissions()`
relations return every row, for administration screens.

## Testing

The package tests run on Testbench and Pest, from the application root:

```bash
php artisan test --compact packages/sentinel/tests
```

They use an in-memory SQLite database by default. Two environment variables
change that:

- `SENTINEL_TEST_DATABASE_URL`: a `pgsql://` or `mysql://` URL. The database
  is emptied before each test, so point it at a throwaway database.
- `SENTINEL_TEST_KEY_TYPE`: `int` (default), `uuid` or `ulid`. The whole suite,
  test subjects included, runs with that key type.

```bash
SENTINEL_TEST_KEY_TYPE=uuid SENTINEL_TEST_DATABASE_URL=pgsql://user:pass@127.0.0.1:5432/sentinel_check \
    php artisan test --compact packages/sentinel/tests
```

## Package layout

```
packages/sentinel/
  composer.json            lahatre/sentinel, PSR-4 Lahatre\Sentinel\
  config/sentinel.php
  database/migrations/     one publishable migration
  resources/lang/          exception messages
  src/
    SentinelServiceProvider.php
    Sentinel.php           facade target: context, flush, prune
    Facades/Sentinel.php
    Context.php            scoped: team, runtime scope
    Settings.php           typed access to config/sentinel.php
    PermissionMemo.php     scoped: query results for one request or job
    PermissionQuery.php    the check queries and the catalog
    ValueResolver.php      values given to writes and query scopes, to keys
    AssignmentWriter.php   give, remove and sync on pivot rows
    Models/Role.php
    Models/Permission.php
    Traits/HasRoles.php    checks, writes, query scopes
    Traits/DefersWritesUntilSaved.php
    Traits/UsesConfiguredKey.php
    Exceptions/
  tests/
    TestCase.php           Testbench; SQLite, PostgreSQL or MySQL
    Support/               test models
    Feature/
```
