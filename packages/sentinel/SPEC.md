# lahatre/sentinel — specification (v1)

Roles and permissions for Laravel, written from scratch. It keeps the data
model people know from spatie/laravel-permission and changes how a check
works, how context is held, and how scopes are declared.

Status: draft, under discussion. Nothing is implemented yet.

## 1. Goals

- A check reads only the data of the subject being checked, never the data of
  other teams.
- One SQL query per subject per request, whatever the number of checks.
- No persistent cache in v1. Results live in memory for one request or one job.
- Context (team, scope) is reset for every request and every job by design,
  so the package works the same under PHP-FPM, Octane and queue workers with
  no listener to enable.
- As few settings as possible. Every setting has a default that works.

## 2. Not in v1

| Feature | Reason |
| --- | --- |
| `Gate::before` hook | Guesses that an ability name is a permission name and that the user holds permissions. Policies call the package themselves. |
| Persistent cache (Redis, file…) | The check is one indexed query. A cache adds invalidation risk for about 1 ms. A per-role cache can come later if a measure shows the need. |
| Wildcards (`catalog_product.*`) | Turns a set lookup into pattern matching. |
| Negative permissions | Not wanted. |
| Auth guards | Replaced by scopes (section 5). |
| Middleware, Blade directives, Artisan commands, events | Not needed to start. Can be added without changing the core. |

## 3. Vocabulary

- **Subject**: the model that holds roles and permissions (a user, a member
  assignment…). It uses the `HasRoles` trait.
- **Permission**: a name such as `catalog_product.update`, in one scope.
- **Role**: a named set of permissions, in one scope, optionally owned by a team.
- **Team**: an optional partition of assignments (an organization, a tenant).
- **Scope**: a namespace for permissions and roles. Two scopes never share a
  permission or a role.

## 4. Tables

Table and column names are configurable (section 9). Defaults below.

### `permissions`

| Column | Type | Notes |
| --- | --- | --- |
| `id` | key type (section 9) | primary key |
| `name` | string | |
| `scope` | string | |
| timestamps | | |

Unique: `(scope, name)`.

### `roles`

| Column | Type | Notes |
| --- | --- | --- |
| `id` | key type | primary key |
| `team_id` | key type, nullable | only when teams are enabled; `null` = global role, usable in every team |
| `name` | string | |
| `scope` | string | |
| `is_active` | boolean, default `true` | an inactive role grants nothing |
| timestamps | | |

Unique: `(scope, team_id, name)`, treating `null` team as one value (global
names are unique too). PostgreSQL uses `NULLS NOT DISTINCT`; other drivers get
an equivalent index.

### `role_has_permissions`

| Column | Notes |
| --- | --- |
| `role_id` | foreign key to `roles`, cascade on delete |
| `permission_id` | foreign key to `permissions`, cascade on delete |

Primary key: `(role_id, permission_id)`.

Kept separate from `model_has_permissions` on purpose: a real foreign key to
`roles` (a polymorphic column cannot have one), the team stays on the role
instead of being repeated on each row, and the lookup filters on one key.

### `model_has_roles`

| Column | Notes |
| --- | --- |
| `role_id` | foreign key to `roles`, cascade on delete |
| `model_type` | morph class of the subject |
| `model_id` | key of the subject |
| `team_id` | only when teams are enabled |
| `expires_at` | nullable timestamp; `null` = never expires |

Unique: `(team_id, role_id, model_type, model_id)`.
Index: `(model_type, model_id, team_id)` for the check query.

### `model_has_permissions`

Same shape as `model_has_roles`, `expires_at` included, with
`permission_id` instead of `role_id`. These are direct permissions: the exception for one subject ("Paul may also
approve"). Roles remain the normal way to grant.

### Rules between tables

- A role only holds permissions of its own scope.
- A subject is only given roles and permissions of its current scope.
- With teams enabled, a subject in team T may be given a role owned by T or a
  global role, never a role owned by another team.
- An assignment row matches only its exact team. A row with team T applies in
  team T only.
- An inactive role stays assigned but grants nothing, and role checks treat
  it as absent. Reactivating it restores everything at once.
- Every access given to a subject, a role or a direct permission, may carry an
  end date, set when the access is given. Once `expires_at` is past, the access
  grants nothing and role checks treat the role as absent. The row stays until
  it is given again or pruned.
- `role_has_permissions` has no end date: a role is a definition, and the time
  limit belongs to who holds it.

## 5. Scope

A scope is a plain namespace, unrelated to authentication. The same model
logged in through `web` or `sanctum` has the same permissions.

There is always exactly one current scope. Resolution for a subject, first
match wins:

1. a scope set at runtime with `Sentinel::useScope('customer')`;
2. the model's static property `protected static string $permissionScope`;
3. `config('sentinel.default_scope')`;
4. the constant `'default'` when the config key is absent.

Typical cases:

- one set of permissions for the whole app: nothing to declare;
- one set per model: one property on each model;
- two sets for the same model (for example customer and staff): call
  `useScope()` once, usually in a middleware, like setting the team.

Permissions and roles created through the package take the current scope when
none is given.

## 6. Context

`Lahatre\Sentinel\Context` holds the current team and the runtime scope. It is
bound with `$app->scoped()`, so Laravel drops it at the start of every Octane
request and every queue job. Nothing leaks from one job to the next.

```php
Sentinel::setTeam($organizationId);   // string|int|Model|null
Sentinel::team();                     // current team key or null

Sentinel::useScope('customer');
Sentinel::scope();                    // runtime scope or null

// Run a callback in another context, then put back the previous values,
// even when the callback throws. Each argument is optional: what is not
// given stays as it is. An explicit `team: null` means "no team".
Sentinel::within(team: $teamId, callback: fn () => $member->assignRole($role));
Sentinel::within(scope: 'customer', callback: fn () => $user->hasPermission('order.create'));
Sentinel::within(team: $teamId, scope: 'customer', callback: fn () => ...);
```

`within()` returns what the callback returns.

`within()` replaces the "save the previous team, set the new one, restore it
in `finally`" pattern, for example when creating an organization and giving
its owner a role in it while the request runs in no team or another team.

With teams disabled, the team is always `null` and `setTeam()` with a non-null
value throws.

## 7. The check

### Public API on the subject (`HasRoles`)

```php
$subject->hasPermission('catalog_product.update');           // bool
$subject->hasAnyPermission('sale.approve', 'sale.confirm');  // bool
$subject->hasAllPermissions('sale.approve', 'sale.confirm'); // bool
$subject->permissionNames();                                  // list<string>, direct and through roles
$subject->directPermissionNames();                            // list<string>, direct only
$subject->permissionNamesViaRoles();                          // list<string>, through roles only
```

Names may be strings or backed enums.

### Flow

The question is: "does subject S have permission P, in the current scope and
team?". The package asks the subject what it may do, instead of asking the
permission who holds it.

1. Look up the memo for the key `(S morph class, S key, scope, team)`.
2. On a miss, run one query that returns the permission names of S. It joins
   two paths with `UNION`:
   - direct: `model_has_permissions` → `permissions`;
   - through roles: `model_has_roles` → `roles` → `role_has_permissions` →
     `permissions`;

   both filtered on the subject, the scope and the team. With teams, the role
   must also be owned by the team or global. Inactive roles are left out.
   Assignment rows already expired, direct or role, are left out.
3. Each row of the query says which path it came from, so the memo stores
   two sets: direct names and names through roles. `permissionNames()` is
   their union. The three name methods share the same single query.
   The memo keeps, for each name, the latest end date among the rows that
   give it (`null` if one of them is permanent), and compares it with the
   current time on every check. An access that ends during a long job stops
   granting at that moment without a new query. The role memo does the same
   per role.
4. Answer by a set lookup. Every later check of the same subject in the same
   request runs no query.

### Unknown names

A name that is not in the set is either "not granted" or "does not exist"
(a typo, or a catalog not yet created).

- **Production**: return `false`. No extra query.
- **Elsewhere** (local, testing…): load the catalog of permission names for
  the scope (one query, memoized) and throw `UnknownPermission` when the name
  is not there. A real refusal still returns `false`.

No setting: the rule follows `app()->isProduction()`.

### Memo

`Lahatre\Sentinel\PermissionMemo` is also bound with `$app->scoped()`.

Every write made through the package (give, revoke, sync, assign, remove,
role permission changes, deletes) clears the whole memo. Writes made outside
the package in the same request must call `Sentinel::flush()`.

Roles have their own memoized query, run only when a role check is made:

```php
$subject->hasRole('seller');          // name, id, enum or Role model
$subject->hasAnyRole('seller', 'manager');
$subject->hasAllRoles('seller', 'manager');
$subject->roleNames();                // list<string>
```

### Checks on a role

A role answers the same questions about its own permissions:

```php
$role->hasPermission('sale.approve');
$role->hasAnyPermission('sale.approve', 'sale.confirm');
$role->hasAllPermissions('sale.approve', 'sale.confirm');
$role->permissionNames();
```

These describe the role's permissions whether it is active or not; whether
the role grants anything is decided on the subject side.

A role uses its own `scope` column, not the current context, and its team
plays no part. One query per role per request (`role_has_permissions` →
`permissions`), kept in the same memo and cleared by the same writes. Unknown
names follow the same rule as for subjects.

## 8. Writes

On the subject:

```php
$subject->assignRole(...$roles);                              // permanent
$subject->assignRoleUntil($expiresAt, ...$roles);             // ends at $expiresAt
$subject->removeRole(...$roles);
$subject->syncRoles(...$roles);

$subject->givePermission(...$permissions);                    // permanent
$subject->givePermissionUntil($expiresAt, ...$permissions);   // expires at $expiresAt
$subject->revokePermission(...$permissions);
$subject->syncPermissions(...$permissions);
```

Expiry rules, the same for roles and direct permissions:

- giving an access that is already there replaces its end date: the last call
  wins (`assignRole()` / `givePermission()` make it permanent, the `…Until()`
  methods set the new date);
- an `…Until()` call with a date in the past throws;
- `syncRoles()` and `syncPermissions()` accept two forms:
  - a list (`syncRoles('a', 'b')`): adds and removes rows only; kept rows keep
    their end date, new rows are permanent;
  - a map from value to date (`syncRoles(['a' => $date, 'b' => null])`): every
    listed row, new or kept, gets exactly that end date, `null` meaning
    permanent; a past date throws before any change;
- the `roles()` and `permissions()` relations expose `expires_at` on the pivot
  for display;
- `Sentinel::pruneExpired()` deletes expired rows from both tables; the
  application schedules it if it wants clean tables. Without it nothing breaks.

Roles are activated and deactivated through the `is_active` column
(`$role->update(['is_active' => false])`); saving a role clears the memo.

On a role:

```php
$role->givePermission(...$permissions);
$role->revokePermission(...$permissions);
$role->syncPermissions(...$permissions);
```

Accepted values: name, id, backed enum, model, or arrays and collections of
them.

Rules:

- Writes always throw on bad input, in every environment: unknown name, wrong
  scope, role owned by another team. Only checks fall back to `false`.
- A sync validates every value before touching the table, so a bad value
  leaves the existing rows unchanged.
- Assigning what is already there is a no-op, without an error and without a
  duplicate row.
- Writes run in the minimum number of queries: one read of current rows, one
  insert, one delete.
- Writing to a subject that is not saved yet waits until it is saved, and does
  not affect other instances.
- Deleting a subject removes its assignment rows. A soft delete keeps them.
- Deleting a role or a permission relies on the foreign keys.

Query scopes on the subject's model:

```php
User::withRole('seller')->get();
User::withoutRole('seller')->get();
User::withPermission('sale.approve')->get(); // direct or through a role
User::withoutPermission('sale.approve')->get();
```

They use the current scope and team, and follow the same rules as checks:
inactive roles and expired accesses do not count. The `roles()`
and `permissions()` relations return every row, for administration screens.

## 9. Configuration

`config/sentinel.php`, all keys optional:

| Key | Default | Purpose |
| --- | --- | --- |
| `models.role` | `Lahatre\Sentinel\Models\Role` | replace with a subclass |
| `models.permission` | `Lahatre\Sentinel\Models\Permission` | replace with a subclass |
| `table_names.*` | `roles`, `permissions`, `role_has_permissions`, `model_has_roles`, `model_has_permissions` | rename tables |
| `column_names.role_pivot_key` | `role_id` | |
| `column_names.permission_pivot_key` | `permission_id` | |
| `column_names.model_morph_key` | `model_id` | |
| `teams.enabled` | `false` | turn teams on |
| `teams.foreign_key` | `team_id` | rename the team column |
| `key_type` | `int` | `int`, `uuid` or `ulid`: the column type of every key column the migration creates (role and permission ids, `model_id`, `team_id`). Must match the application's own keys. |
| `default_scope` | `'default'` | scope when the model declares none |

The migration reads this file, so teams and key type must be set before
migrating. One key type covers everything: an application whose subjects or
teams use another key type than the rest edits the published migration.

## 10. Package layout

```
packages/sentinel/
  composer.json            lahatre/sentinel, PSR-4 Lahatre\Sentinel\
  config/sentinel.php
  database/migrations/     one publishable migration
  src/
    SentinelServiceProvider.php
    Sentinel.php           facade target: context, flush
    Context.php            scoped: team, runtime scope
    PermissionMemo.php     scoped: per-subject sets
    PermissionQuery.php    the UNION query and the role query
    Models/Role.php
    Models/Permission.php
    Traits/HasRoles.php    checks, writes, query scopes
    Exceptions/
  tests/
    TestCase.php           Testbench, SQLite in memory
    Support/               test models
    Feature/
    Unit/
```

Same conventions as `packages/response-selection`: Testbench, Pest, no
dependency on the application's modules.

## 11. Tests

Inspired by spatie's suite (`tests/Traits`, `tests/Models`), minus what does
not apply here (global cache, `Gate::before`, guards, Octane listener,
wildcards, middleware, Blade).

### Taken from spatie, adapted

- give, revoke and sync permissions on a subject and on a role, with names,
  ids, enums, models, arrays and collections;
- assign, remove and sync roles, same input forms;
- assigning twice is a no-op;
- a sync with one bad value leaves existing rows unchanged;
- unknown or wrong-scope values throw on write;
- writes before the subject is saved, without affecting other instances;
- writes stay within the minimum number of queries;
- has / any / all for permissions and roles, direct and through roles;
- `permissionNames()` merges direct and role permissions without duplicates;
- query scopes with and without roles and permissions;
- delete removes pivot rows, soft delete keeps them;
- works when lazy loading is forbidden (`Model::preventLazyLoading()`);
- custom role and permission models;
- teams: same role in two teams, sync in one team leaves the other untouched,
  query scopes per team, global roles usable in every team, a role of team A
  refused in team B;
- string `"0"` is a valid value.

### Specific to sentinel

- one query for many checks of the same subject in one request, the three
  name methods included;
- direct and through-role names are told apart, and a name present on both
  paths appears once in `permissionNames()`;
- role checks: has / any / all / names, one query per role, unknown names;
- an inactive role grants nothing and is absent from role checks and query
  scopes, but stays in `roles()`; reactivation restores it;
- expiry, for role assignments and direct permissions alike: an expired
  access grants nothing and is absent from names, role checks and query
  scopes; one ending during the request stops granting without a new query;
  a name given by a permanent row and an expiring row stays granted after the
  expiring one ends; the last give wins on the end date; a past date throws; a
  list sync keeps end dates of kept rows; a map sync sets each listed end date
  exactly; pruning removes only expired rows, from both tables;
- a check of subject A never reads rows of subject B or of another team;
- the memo is cleared by every write through the package;
- `Sentinel::flush()` makes the next check read again;
- context reset: a team or scope set in one job is gone in the next job, and
  the same for two Octane-style requests (`forgetScopedInstances()`);
- `within()` puts back the previous team and scope, also when the callback
  throws, leaves untouched what was not given, and returns the callback's
  result;
- unknown name: exception outside production, `false` in production, no
  catalog query in production;
- scope resolution order: runtime, model property, config, `'default'`;
- the same model under two scopes holds two separate sets;
- `setTeam()` with a value throws when teams are disabled;
- key types `int`, `uuid` and `ulid`.

## 12. After v1: moving the application

Out of this document's scope; listed so it is not forgotten.

- replace spatie in the `iam` module, keeping the `iam_` table names through
  `table_names`;
- `MemberRole` keeps one role through `role_id`; whether it also uses
  `model_has_roles` is the application's choice (see the earlier review);
- move the application tests that give direct permissions to assignments.
