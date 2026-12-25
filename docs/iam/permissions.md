# Roles and Permissions

This project uses `lahatre/sentinel` (`packages/sentinel`, see its
[README](../../packages/sentinel/README.md)) for team-aware roles and
permissions. This document describes the project-specific conventions and
runtime behavior.

## 1. Philosophy and goals

- **UUIDs by default:** All primary and foreign keys use UUIDs.
- **Team context:** Each request operates in one organization, which is the
  sentinel team (`team_id`).
- **Built-in permissions:** The system discovers and registers system
  permissions and roles that users cannot modify, providing a stable baseline.
- **Simple naming:** Permissions follow a predictable `[model].[action]`
  convention, for example `catalog_product.create`. Sentinel refuses any other
  shape: lowercase segments of letters, digits and underscores joined by dots.
- **One function per session:** A member acts under one role at a time, the
  `MemberRole` their token selects. Its permissions are those of that role
  only, so a member does only what the chosen function allows.

## 2. Configuration (`sentinel.php`)

`@app-modules/iam/config/sentinel.php`, applied by `IamServiceProvider` over
the package defaults:

- **Custom models:** `Lahatre\Iam\Models\Permission` and
  `Lahatre\Iam\Models\Role`, which extend sentinel's models.
- **Table names:** Tables use the `iam_` prefix to make ownership by the
  identity module explicit.
- **Keys:** `key_type` is `uuid`.
- **Teams:** enabled. A role belongs to one organization (`team_id`) or is
  global (`team_id = null`); only built-in global roles are usable, see
  `Role::isUsableIn()`.

## 3. Migrations

`@app-modules/iam/database/migrations/..._create_permission_tables.php` runs
sentinel's migration under that configuration, then adds the iam columns:

- **`iam_permissions`:** Stores no display text. `PermissionResource` derives
  `title` and `description` from the name `<model_alias>.<action>` with the
  `iam::console.permissions.*` keys, in the request locale.
- **`iam_roles`:** Adds `description` for organization roles. A built-in role
  is a global one (`team_id` null): the API renders `is_builtin` from it. It
  stores no description: the role
  resources translate it from `SysRole` in the request locale. `Role` uses
  `SoftDeletes`, so sentinel adds `deleted_at`, ignores deleted roles and lets
  their names be reused.
- `iam_model_has_roles` and `iam_model_has_permissions` are created but stay
  empty: a member's role is `iam_member_roles.role_id`, and no model uses
  `HasRoles` or `HasPermissions` today.

## 4. Morph Map And System Permission Discovery

Morph aliases are the stable model identifiers used by both polymorphic
relations and permission names. Policies declare which permissions exist. The
complete lifecycle is:

1. `MorphMapRegistry` discovers concrete models and registers aliases from
   their singular table names, such as `catalog_products` becoming
   `catalog_product`.
2. `morph-map:cache` writes the immutable deployment cache used by normal
   application boots.
3. `permissions:discover` resolves every model through that registry, asks
   its policy which actions it declares, and synchronizes the permissions and
   built-in roles.

### Declaring permissions on a policy

A policy lists the actions it checks on its own model with the
`Lahatre\Shared\Policies\Permissions` class attribute:

```php
#[Permissions(['view', 'create', 'update', 'approve', 'confirm', 'cancel'])]
class SalePolicy extends BasePolicy
```

- The usual actions are `view`, `create`, `update` and `delete`; a policy
  declares only those it checks, plus its own actions (`approve`,
  `manage_prices`, ...). A sale is never deleted, so `SalePolicy` declares no
  `delete`.
- `withoutView: [...]` names declared actions that must not grant `view` of
  the model. It must list declared actions only.
- A model without policy, or whose policy has no attribute, gets no
  permission. Extensions and technical records of a resource (`sale_line`,
  `catalog_product_variant`, `catalog_item_price`, `master_address`, ...)
  have no policy and are reached through their parent's permissions.
- A policy may check a permission another policy declares (borrowing), but it
  declares only actions of its own model. `CheckoutPolicy` and `TrialPolicy`
  check `billing_subscription.view`, declared by `SubscriptionPolicy`, and have
  no attribute.

### Discovery

-   **File:** `app-modules/iam/src/Console/Commands/DiscoverSysPermissions.php`
    with `Lahatre\Iam\Services\PermissionCatalog`.
-   **Process:**
    1. It scans Eloquent models in `app-modules/*/src/Models`.
    2. It resolves each model's alias through `MorphMapRegistry` and its
       policy with `Gate::getPolicyFor()`, then creates
       `<alias>.<action>` for each action of the policy's `#[Permissions]`,
       for example `catalog_product.view` or `master_label.delete`.
    3. It reports models without a registered morph alias and models whose
       policy declares nothing.
    4. It deletes permissions the code no longer declares, with their role
       grants, so the database matches the code.
    5. It creates or updates the built-in Administrator role;
       Administrator receives all permissions.

The table-based alias prevents collisions when models have distinct prefixed
tables. Two models must not share a table unless they intentionally share the
same morph identity.

### Checking in policies

Policies call `BasePolicy::canModel()` or `canOnModel()` so permission names
are resolved from the same morph registry:

- The action is a string literal, so tests can compare it with the
  declarations.
- The permission checked must be declared by the policy of the model checked
  (the class passed to `canModel()`, or the model given). In the testing
  environment an undeclared permission throws a `LogicException`; elsewhere a
  missing permission denies access by returning `false`.
- An ability needing several permissions requires each of them (`&&`), never
  one of them (`||`). `UnitPolicy::upsert()` receives whether the payload
  creates and whether it updates units, and requires `create`, `update` or
  both accordingly.

`tests/Feature/Architecture/PolicyPermissionsTest.php` checks these rules:
literal actions, checks matching declarations, every declared action checked
somewhere, one model per declaring policy, and no `||` between two checks.

`view` covers both reads: a policy's `list` and `retrieve` abilities check
`<alias>.view`. Ability names stay Laravel's (`list`, `retrieve`, `create`,
`update`, `delete`); only permission names use `view`.

### Implied view

Any declared action other than `view` grants `view` of the same model, unless
it is listed in `withoutView`: `tax_profile.simulate` lets a seller simulate
taxes without reading tax profiles. A role holding only `catalog_product.update` can therefore list and
retrieve products. Nothing is implied when the policy does not declare `view`
(`NotePolicy`).

The implied `view` is computed by `BasePolicy::canModel()` when checking, never
stored: removing every other action leaves only an explicit `view`.
`GET /v1/auth/current-permissions` answers effective permissions, implied
`view` included. The permission catalog (`GET /v1/iam/permissions`) and a
role's `include=permissions` answer what is stored.

The role API uses `iam_role.view`, `create`, `update`, and `delete`.
Its policy allows reads for built-in global roles and current-organization
roles. Updates and deletes require a current-organization role. Role responses render permissions only when
`include=permissions` is requested. `permission_ids` replaces role permissions on create and, when
supplied, on update. An omitted update field leaves them unchanged.
Roles are soft-deleted only when they have no active member-role assignment;
deleted roles are excluded from API reads and permission checks, and their
names can be reused.

After adding, removing, or renaming a model, a morph alias or a policy
declaration, run the commands in this order:

```bash
docker compose exec -T app php artisan morph-map:cache --no-interaction
docker compose exec -T app php artisan permissions:discover --no-interaction
```

The morph-map cache must be regenerated before permission discovery so the
permission names and policy lookups use the same aliases. The Doctor
diagnostic `PermissionCatalogIsSynced` reports declared permissions missing
from the database and stored permissions no policy declares any more.

### Module permissions

The Master notes policy declares `master_note.delete`, `master_note.pin`,
`master_note.mention` and `master_note.visibility_organization`. Note policies
need no permission to read the organization's notes or to edit and delete
one's own, while keeping these explicit permissions for
collective display and visibility actions.

Prices (`catalog_item_price` and its taxes) are read through the item's
`view` and written through `manage_prices` on `catalog_product` (for its
variants), `catalog_bundle` or `catalog_service`, so who sets prices may
differ from who describes items. Variants are managed through
`catalog_product.create_variant`, `update_variant` and `delete_variant`;
bundle items through `catalog_bundle.manage_composition`; option values
through their option; addresses and contacts through `customer_customer.update`.

The tax module uses `tax_tax` (taxes) and `tax_profile` (tax profiles), plus
`tax_profile.simulate`. A seller needs only `tax_profile.simulate` to
simulate the taxes of a sale, which does not grant `tax_profile.view`
(`withoutView`); simulating inactive profiles or taxes also needs
`tax_profile.update`. Brackets, dependencies and profile lines are written
with their tax or profile. See the [tax module](../modules/tax.md#permissions).

The sale module declares `sale_sale.view`, `create`, `update`, `approve`
(approve and reject), `confirm`, `cancel`, `keep_approved_prices` (selling
at the approved prices when the catalog moved since; it alone does not grant
`view`, it comes on top of `confirm`), `change_sources` (replacing
where the goods of a validated sale leave from), the fulfillment gestures and the return gestures, and `sale_setting.view` and
`update`. Writing a draft and validating, reopening or abandoning a sale need
`sale_sale.update`. A sale is never deleted, so there is no
`sale_sale.delete`. Fulfillments are gestures on the sale:
`create_fulfillment`, `update_fulfillment`, `delete_fulfillment`,
`prepare_fulfillment` (ready and back to draft), `complete_fulfillment` and
`cancel_fulfillment` (erasing a completed one recorded by mistake); reading them is `sale_sale.view`, implied by any of these. Returns are too:
`create_return`, `update_return`, `delete_return`, `complete_return` and `cancel_return`. Lines, their
sources, fulfillments, returns and transitions have no permission of their own.
See the [sale module](../modules/sale.md#permissions).

## 5. Checking a permission

`BasePolicy::can()` asks the role of the current session:
`authContext()->role()->hasPermission($name)`. `AuthContext` has already
checked that the member, its assignment and the role are active and belong to
the organization. Sentinel keeps a role's permission names in memory for the
request, so a request runs one query per role whatever the number of checks.
A permission name missing from the catalog denies access (`UnknownPermission`
is caught), as for a permission the role does not hold.

## 6. Team-context middleware

`Lahatre\Iam\Http\Middleware\SetTeamPermissionsId` runs on every
authenticated request through the `auth.api` middleware group in
`bootstrap/app.php`. It requires a valid organization and member-role context
and calls `Sentinel::setTeam()` with the organization. `currentOrganizationId()`
and the factories read it back through `Sentinel::team()`. The context is
scoped: it is empty again at the start of every request and every queue job.

## 7. Platform access

Platform access is for the people who operate the platform. It is separate
from organization permissions: no `<model_alias>.<action>` permission, and no
role, including Administrator, grants it.

- **Membership:** a row in `iam_platform_users` (`PlatformUser`, unique
  `user_id`). The `iam_platform_user` model has no policy, so discovery
  creates no organization permission for it. Membership is managed
  only from the console:

  ```bash
  docker compose exec -T app php artisan iam:platform-access user@example.com
  docker compose exec -T app php artisan iam:platform-access user@example.com --revoke
  ```

- **Token level:** a token works at exactly one level. Its `metadata.platform`
  marker is `false` when the token is issued. `POST /v1/auth/switch-platform`
  answers 403 unless the user is a platform user; otherwise it sets the marker
  and clears the organization fields. `POST /v1/auth/switch-member-role`
  clears the marker. A platform token has no organization context, so
  `auth.api` routes deny it.
- **Routes:** platform routes use the `auth.platform` middleware group.
  `EnsurePlatformAccess` accepts a request only when the token is marked
  platform and the user is still in `iam_platform_users`, so a revocation takes
  effect on the next request. The result is kept in `AuthContext`.
- **Authorization:** the `operate-platform` Gate is the only decision point and
  stays query-free. Platform users can perform every platform action for now;
  granular abilities can be added beside the Gate later.
