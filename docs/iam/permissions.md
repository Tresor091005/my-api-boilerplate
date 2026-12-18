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
relations and generated permissions. The complete lifecycle is:

1. `MorphMapRegistry` discovers concrete models and registers aliases from
   their singular table names, such as `catalog_products` becoming
   `catalog_product`.
2. `morph-map:cache` writes the immutable deployment cache used by normal
   application boots.
3. `permissions:discover` resolves every model through that registry and
   synchronizes the corresponding built-in permissions and roles.

The `permissions:discover` command creates the baseline permissions for all
registered module models.

-   **File:** `app-modules/iam/src/Console/Commands/DiscoverSysPermissions.php`
-   **Process:**
    1. It scans Eloquent models in `app-modules/*/src/Models`.
    2. It resolves each model through `MorphMapRegistry` and creates five
       permissions: `list`, `retrieve`, `create`, `update`, and `delete`, unless
       the model alias is listed in `iam.system_permissions.skip_models`.
    3. Permission names use the registered morph alias, for example
       `catalog_product.retrieve`, `inventory_item.update`, or
       `master_label.delete`.
    4. Models listed in `skip_models`, or without a registered morph alias, are
       skipped and reported.
    5. It creates or updates the built-in Administrator role;
       Administrator receives all permissions.

The table-based alias prevents collisions when models have distinct prefixed
tables. Two models must not share a table unless they intentionally share the
same morph identity.

Policies should call `BasePolicy::canModel()` or `canOnModel()` so permission
names are resolved from the same morph registry. If a permission is missing,
policy authorization denies access by returning `false`.

The role API uses `iam_role.list`, `retrieve`, `create`, `update`, and `delete`.
Its policy allows reads for built-in global roles and current-organization
roles. Updates and deletes require a current-organization role. Role responses render permissions only when
`include=permissions` is requested. `permission_ids` replaces role permissions on create and, when
supplied, on update. An omitted update field leaves them unchanged.
Roles are soft-deleted only when they have no active member-role assignment;
deleted roles are excluded from API reads and permission checks, and their
names can be reused.

After adding, removing, or renaming a model or morph alias, run the commands in
this order:

```bash
docker compose exec -T app php artisan morph-map:cache --no-interaction
docker compose exec -T app php artisan permissions:discover --no-interaction
```

The morph-map cache must be regenerated before permission discovery so the
permission names and policy lookups use the same aliases.

The command synchronizes generated permissions and built-in roles. It does not
remove permissions for models that no longer exist, so historical or custom
permissions must be reviewed separately before cleanup.

Modules may define additional model actions through the IAM system-permissions
configuration. These actions are merged with the standard CRUD actions during
discovery. The Master notes module currently defines:

- `master_note.pin`
- `master_note.mention`
- `master_note.visibility_organization`

The same configuration can skip CRUD permission generation for models that are
only extensions or technical records of another resource. The current skipped
models are:

- `catalog_bundle_item`, managed through `catalog_bundle.manage_composition`;
- `catalog_item_price` and the taxes a price contains
  (`catalog_item_price_tax`), read through the item's `retrieve` and written
  through `manage_prices` on `catalog_product` (for its variants),
  `catalog_bundle` or `catalog_service`, so who sets prices may differ from who
  describes items;
- `catalog_option_value`, managed through the parent option's permissions;
- `catalog_product_variant`, managed through `catalog_product.create_variant`,
  `catalog_product.update_variant`, and `catalog_product.delete_variant`;
- `master_address` and `master_contact`, managed through
  `customer_customer.update` on customer-owned endpoints;
- `billing_checkout`, read through `billing_subscription.retrieve` and
  started through `billing_subscription.pay`;
- `tax_bracket` and `tax_dependency`, written with their tax through
  `tax_tax.create` and `tax_tax.update`;
- `sale_line` and `sale_transition`, reached through their sale
  (`sale_sale.*`);
- `tax_profile_line`, written with its profile through `tax_profile.create`
  and `tax_profile.update`; a custom grid is `tax_bracket` rows of the line,
  written the same way.

The tax module uses the five generated permissions of `tax_tax` (taxes) and
`tax_profile` (tax profiles), plus `tax_profile.simulate`. A seller needs only
`tax_profile.simulate` to simulate the taxes of a sale; simulating inactive
profiles or taxes also needs `tax_profile.update`. See the
[tax module](../modules/tax.md#permissions).

The sale module uses the generated permissions of `sale_sale` (sales), plus
the actions `sale_sale.approve` (approve and reject), `sale_sale.confirm` and
`sale_sale.cancel`. Its settings (`sale_setting`) open only
`sale_setting.retrieve` and `sale_setting.update`. Writing a
draft and validating, reopening or abandoning a sale need
`sale_sale.update`. A sale is never deleted, so `sale_sale.delete` opens
nothing. `sale_line` and `sale_transition` are skipped: lines and transitions
have no permission of their own and are reached through their sale. See the
[sale module](../modules/sale.md#permissions).

The Catalog bundle and product capabilities, `billing_subscription.pay` and the
sale actions are declared as additional actions on their parent model in
`iam.system_permissions.additional_actions`.

Note policies may intentionally bypass standard CRUD permissions for
author-owned operations while retaining these explicit permissions for
collective display and visibility actions.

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
  `user_id`). The `iam_platform_user` model is listed in `skip_models`, so
  discovery generates no organization permission for it. Membership is managed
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
