# Module map

The application is organized as independent modules under `app-modules/`.
Each module owns its routes, source code, database migrations, resources, and
tests. The root `App` namespace contains framework-level wiring only.

| Module | Responsibility | Public surface | Documentation status |
| --- | --- | --- | --- |
| `iam` | Users, Sanctum tokens, organizations memberships, roles, permissions, authentication context | `/v1/auth/*` | Authentication, membership context, permissions, and policy boundaries are documented. |
| `organization` | Organization lookup and initialization contract used by IAM | No public routes currently | Internal support module; no standalone CRUD API. |
| `catalog` | Categories, products, variants, options, and option values | `/v1/catalog/*` | [Module README](../app-modules/catalog/README.md) and feature blueprints. |
| `master` | Currencies, units, unit conversion, grouped labels, and cached reference data | `/v1/master/*` | Reference-data and cache behavior documented in [caching and consistency](development/caching-and-consistency.md). |
| `inventory` | Generic inventory item/location registration, ledger transactions, stock queries, lots, costs, and reversals | `/v1/inventory/*` | [Module README](../app-modules/inventory/README.md) and module docs. |
| `library` | Private organization files, logical folders, quotas, authorized streaming, and storage reconciliation | `/v1/library/*` and `library:reconcile` | Runtime contract is defined by the module configuration, routes, and tests. |
| `customer` | Customer identity and organization-scoped polymorphic addresses and contacts | `/v1/customer/*` | Customer module documentation and feature tests. |
| `billing` | Code-declared features, platform plans and versions, organization subscriptions paid through checkouts | `/v1/billing/*`, `billing:features:check` and `billing:checkout:confirm` | [Billing module](modules/billing.md). |
| `tax` | Organization taxes, brackets, dependencies, tax profiles, and the calculation engine (`TaxInterface`) | `/v1/tax/*` | [Tax module](modules/tax.md). |
| `sale` | Sales with their priced and taxed lines, three fixed sale modes with the organization's default mode, credit with a payment due date, and the gestures from draft to confirmation on the shared state machine | `/v1/sale/*` | [Sale module](modules/sale.md). |
| `import-export` | CSV and Excel files in and out for the datasets other modules register: upload, column mapping, check without writing, import by resumable chunks, rejected rows, exports | `/v1/import-export/*`, `import-export:purge` and `import-export:fail-stalled` | [Import/Export specification](../app-modules/import-export/docs/specs/import-export.md). |
| `shared` | Cross-module exceptions, traits, generators, state machines, morph-map registry, pagination, handles, and model discovery | Artisan commands and internal contracts | Cross-cutting behavior documented in [Shared module](modules/shared.md) and [application runtime](architecture/application-runtime.md). |

Detailed module notes:

- [Billing](modules/billing.md)
- [IAM](modules/iam.md)
- [Master](modules/master.md)
- [Organization](modules/organization.md)
- [Sale](modules/sale.md)
- [Shared](modules/shared.md)
- [Tax](modules/tax.md)

## Dependency direction

- `shared` provides infrastructure and must not depend on business modules.
- `organization` provides the organization lookup contract consumed by IAM.
- `iam` establishes authentication context and permissions-team context.
- `master` provides currencies, units, conversions, and labels.
- `catalog` may use shared infrastructure and public contracts from other
  modules, but must not import another module's internal implementation.
- `inventory` is package-oriented: the host application supplies the concrete
  item and location models through `HasInventoryItem` and
  `HasInventoryLocation`.
- `library` owns global file resources and logical folders. File associations
  will be owned by the attachment model/table once that contract is implemented;
  Library deletion must then verify those attachments before soft-deleting a file.
  Business modules never receive physical storage keys.
- `customer` may consume the public polymorphic address and contact primitives
  from `master`; it does not own those shared tables.
- `customer` depends on `catalog` for the price level a customer is sold at
  (`customer_customers.price_level_id`). It tags its
  `PriceLevelUsageInterface` implementation so a level in use is not deleted;
  catalog never imports customer code. It reads the organization's current day
  through `OrganizationInterface::today()` to refuse a past
  `payment_due_date`.
- `import-export` depends on `shared`, `organization` and `iam` only and knows
  no business data. A module depends on it to offer a dataset: it registers an
  `ImporterInterface` and an `ExporterInterface` in the `DatasetRegistry`, and
  its own services do the writing. `customer` does it today.
- `tax` depends on `master` (units, currencies) and `organization` (functional
  currency). `catalog` depends on `tax`: it stores `catalog_items.tax_profile_id`,
  checks assignments through `TaxInterface`, and tags
  its `TaxProfileUsageInterface` implementation as a source of profile usage,
  so profile changes are checked against the items using them. The tax module never imports catalog code.
- `catalog` depends on `organization` to check that a price level's currency
  is enabled.
- `sale` depends on `shared`, `master`, `organization`, `catalog`, `customer`
  and `tax`, through their public contracts: `CatalogInterface::sellableItems()` (each line at its own level),
  `CustomerInterface::walkInCustomer($organizationId)`, `OrganizationInterface` (functional
  currency, `today()`) and `TaxInterface::resolveMany()`. None of them imports sale code.
  `customer` also holds the `payment_due_date` and `is_walk_in` columns the
  sale reads.

The architecture tests in `tests/Feature/Architecture` enforce the dependency
boundaries and should be updated when a new module contract is introduced.
