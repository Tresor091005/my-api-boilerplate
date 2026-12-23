# Domain data model

This is the domain-oriented map of the persisted model. The migration files
remain the schema authority; this page explains how the tables work together.

## Identity and authorization

- `iam_users` stores users and uses soft deletion.
- `organization_organizations` stores organizations and uses soft deletion.
- `iam_organization_members` links users to organizations.
- `iam_member_roles` assigns roles to organization members and carries the
  selected role context used in Sanctum token metadata.
- `iam_roles`, `iam_permissions`, and `iam_role_has_permissions` implement
  role and permission authorization through sentinel. A member's role is
  `iam_member_roles.role_id`; sentinel's `iam_model_has_*` tables stay empty.
- `personal_access_tokens` stores Sanctum tokens, including JSON metadata used
  to restore the selected organization/member-role context.

The selected organization is an authorization boundary, not merely a display
preference. Application services and queries must preserve it explicitly.

## Master data

- `master_currencies` stores currency codes and precision.
- `master_unit_groups` owns coherent unit families.
- `master_units` stores units and their ratio to the group base unit. Tenant
  units use `organization_id`; system units have a null organization.
- `master_labels` stores normalized labels.
- `master_labelables` links labels to arbitrary labelable models by morph type,
  model ID, and label group.

Currency amounts are converted to integer minor units using currency precision.
Unit quantities use ratio-based decimal conversion with BCMath precision.

## Catalog

- `catalog_categories` is hierarchical and soft-deletable.
- `catalog_products` is the product root and may belong to many categories and
  options.
- `catalog_items` stores the organization-scoped operational identity, SKU,
  unit group, active state, and lifecycle for concrete catalog items.
- `catalog_product_variants` belongs to a product and shares its UUID with one
  `catalog_items` row. It stores presentation, options, labels, and the
  calculated name, but no operational SKU or inventory configuration.
- `catalog_options` owns `catalog_option_values`.
- `catalog_stock_locations` stores the organization-owned, flat stock locations
  used by the Catalog domain. Each location implements `HasInventoryLocation`,
  which keeps the Inventory ledger independent of business naming. A location
  may have one primary Master address.
- Product/variant option selections use explicit pivot models so product and
  option ownership can be validated.
- `catalog_bundles` shares its UUID with a stockable CatalogItem and its own
  InventoryItem. Bundle stock operations use the Catalog stock-location domain.
  Bundle items reference component CatalogItems, store the target type as a
  string, and expose a public nested mutation API. They do not define
  type-specific target relations. Their quantity is stored in the component's
  ratio-1 base unit, while `display_unit_code` selects a compatible
  presentation unit.
- Stock transfer lines follow the same rule: the quantity entered in a unit of
  the item's unit group is stored in its ratio-1 base unit, `display_unit_code`
  keeps the entered unit for display, and completion hands the base quantity
  to Inventory.
- `catalog_stock_adjustments` applies as soon as it is created and is never
  edited or deleted, so it carries `created_by` and no soft delete. Its lines
  keep the quantity before and after, in base units, and the cost of the gap.

Catalog business records are organization-scoped and soft-deletable where the
model supports lifecycle deletion. Nested routes use scoped bindings for
parent/child ownership.

## Inventory ledger

- `inventory_items` and `inventory_locations` are morph-linked adapters around
  host application models. Product inventory items point to CatalogItem, not
  ProductVariant.
- InventoryItem.sku is a denormalized cache. CatalogItem.sku is the source of
  truth.
- CatalogItem.item_type is an explicit discriminator. It currently contains
  `catalog_product_variant` and `catalog_bundle`, so the referenced business type remains identifiable even
  when the CatalogItem is read without a type-specific relation. The enum maps
  the discriminator to its model class; a batch target loader can be added when
  a cross-type read projection needs eager loading.
- `inventory_items.stock_tracking_enabled` is the inventory-owned switch that
  allows new movements. Catalog variants do not duplicate this setting.
- `inventory_stocks` stores the current lot-level quantity with its
  `base_unit_code`, currency, exact cost, expiration, and metadata snapshot.
- `inventory_transactions` is the immutable operation header. It carries the
  transaction type, idempotency key, reference morph, reversal link, and
  metadata snapshot.
- `inventory_movements` stores individual item/location movements in
  `base_unit_code` and links them to stock, units, currencies, and related
  transfer movements.

Transactions are the source of truth for quantity changes. Stock rows are the
current materialized state used for fast reads. Mutations run inside database
transactions, lock relevant stock rows, and use idempotency/payload hashing to
make retries safe. Reversals create compensating ledger activity rather than
rewriting the original transaction.

## Framework tables

The root database also contains sessions, cache/cache locks, jobs, failed jobs,
job batches, and Telescope entries. These tables belong to infrastructure and
are not business aggregates.

## Soft deletion and historical references

Soft-deleted units and currencies remain resolvable through inventory history
relations with `withTrashed()`. This preserves the meaning of historical
movements even after reference data is retired. New validation generally
rejects soft-deleted references.
