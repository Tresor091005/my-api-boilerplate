## Next steps

Planned on 2026-10-29, in this order:

1. [x] **Finish billing.** Plans, subscriptions paid through checkouts, trials,
   access for subscribers only, and plan features checked where they are used
   (one example per type). See [Billing module](modules/billing.md); what is
   left is listed there under its open questions.
2. **Price and tax on catalog items.**
   - [x] Tax: the `tax` module, and a tax profile or none on each item
     (`catalog_items.tax_profile_id`). See [Tax module](modules/tax.md).
   - [x] Price: named price levels per organization, each in one enabled
     currency, and on each variant, bundle or service one price per level and
     sale unit (`catalog_price_levels`, `catalog_item_prices`). Every
     organization that prices an item without naming a level gets one built-in
     level (`standard`, in the functional currency), created by that first
     price and never deleted.
   - Prices including tax. A price states the taxes its amount already
     contains, among those of the item's tax profile; the item's other taxes
     are added on top. The choice is per price, not per level, because the
     taxes come from the profile of each item.
     - [x] The taxes a price contains (`catalog_item_price_taxes`), stated when
       the price is created and changed on the price.
     - [x] The tax module derives the amount before tax from such a price,
       line by line with the real quantity; the displayed price stays exact.
       See [amounts that already contain taxes](modules/tax.md#amounts-that-already-contain-taxes).
     - [x] A price is refused when its taxes cannot be taken out of it, also
       when the item's profile, a tax or a tax profile changes later; the way
       out is always to change the taxes the price contains first.
3. [x] **Sale, first slice: the sale up to its confirmation.** Built in the
   `sale` module; see [Sale module](modules/sale.md) for how a sale moves, who
   acts and what its conditions are.
   - [x] The module, the three fixed sale modes and the organization's default
     mode, the customer's payment due date and the walk-in customer, the
     catalog's `sellableItems()` entry point.
   - [x] The draft (create, replace, read, list), then validating, approving,
     rejecting, reopening, abandoning, confirming, cancelling and resuming.
     Confirmation calculates the sale again at its approved prices, asks the
     cashier before keeping them when the catalog moved since, refuses a tax
     that changes an amount, and makes the sale `active`. It creates no
     invoice and takes no stock out yet.
     Cancelling puts an active sale in `cancelling`; the system makes it
     `cancelled` once the later slices give back what was done.
   - [x] Documentation, API client entries and demo data.
   - A sale has one currency. Each line names the price level and the amount
     the seller chose: the system never picks a price, it checks the one sent
     (the item's price at the customer's own level when it has one, the price
     still the one read). In this slice a sale is in the functional currency
     only, because tax calculation refuses any other.
   - Every sale has a customer. A walk-in customer serves counter sales; it is
     created the first time an organization needs it.
   - A line holds the item, the sale unit and a whole quantity, and copies the
     item name, the SKU, the unit and the unit price; the sale copies the name
     of its price level.
     Its amounts carry the names of the tax result: `amount`, `base_amount`,
     `included_tax_amount`, `added_tax_amount`, `total_amount`, with
     `tax_result` keeping the calculation made through `TaxInterface`
     (`TaxResultViewData`, `schema_version` 2). A confirmed sale never
     changes, so later price changes leave past sales intact. There is no VAT column and
     no discount yet.
   - Services are not sold yet. Before they are, master needs unit groups for
     time and count (hour, day, session): it has none today.
   - **Later slices**, in this order:
     - Charges. The amount is typed; a charge has a tax profile or none and
       goes through the same calculation as a line. A charge may be added to
       a confirmed sale: what that means once the single invoice of the first
       invoicing mode exists is settled then.
     - Taxes chosen by context, such as Benin's AIB depending on the
       customer: a `tax_rules` layer selecting the profiles of a sale before
       calculation. Until then each line takes the profile of its item and
       keeps the profile used.
     - Invoices, with document-level rounding (per invoice and rate) on top
       of the per-bracket rounding; then payments and their allocation; then
       fulfillment taking stock out, which needs both to check the paid
       share.
     - Returns ([spec](../app-modules/sale/docs/specs/return.md)), credit notes
       and refunds.
     - Correction of a confirmed sale: reducing, raising or exchanging a line.
       Until it exists, goods brought back for good to a `bill_and_hold` sale stay
       blocked for it, since nothing says it no longer owes them.
     - Once these pieces exist one by one, list what users really do (replace,
       exchange, take back and refund, deliver more) and offer each as one
       gesture that runs them together. What falls between two pieces is looked
       for then.
   - The data model is in `sale.pdf` and `Sale-boilerplate.png`. The payment
     methods an organization may use are a natural choice feature for plans.
     The rest of what each later slice leaves open is listed in the
     [sale module](modules/sale.md#left-for-later-slices).

## Current status

### Already usable

- [x] `category`: API CRUD in `catalog`, with filters, hierarchy, business
  assertions, and service tests.
- [x] `product`: API CRUD in `catalog`, with categories, variants, and loading
  of the main relations.
- [x] `variant`: CRUD under `products.variants`; every variant has an
  inventory item, while inventory-owned tracking configuration remains on that
  item.
- [x] `option`: API CRUD in `catalog`, with value management.
- [x] `option value`: API CRUD under `options.values`.
- [x] `unit`: Group and unit reads plus upsert in `master`, with cache and tests.
- [x] `currency`: Listed reads in `master`.
- [x] `label`: Group-based attach, detach, and synchronization; single-group read
  scopes; and tests.
- [x] `inventory item`: Creation, update, deletion, and reads through
  `inventory`.
- [x] `inventory stock`: `in`, `out`, `transfer`, and `adjustment` transactions,
  plus individual lot reads, expiration filtering, movement reads, and
  aggregated quantity/value summaries.
- [x] `permission`: Available for reading the current context through
  `current-permissions` and listing the full catalog through `/v1/iam/permissions`.
- [x] `role`: CRUD API for organization roles, with read-only system roles.
- [x] `user`: Email OTP login and signup, account reads, member-role switching,
  logout, and session management. See [email OTP and sessions](modules/iam.md#email-otp-and-sessions).
- [x] `customer`: Identity CRUD API with organization-scoped polymorphic
  addresses and contacts.
- [x] `tax`: Organization taxes (percentage or fixed, progressive brackets,
  dependencies), tax profiles with standard/custom/zero/exempt treatments,
  `catalog_items.tax_profile_id`, and a batch calculation engine
  (`TaxInterface`) returning the explainable result a document will freeze.
- [x] `sale`: Three fixed sale modes with the organization's default mode,
  credit sales with an approval and a payment due date, sales with lines
  priced and taxed through the catalog and `TaxInterface`, and the gestures
  from draft to
  `active` (validate, approve, reject, reopen, abandon, confirm, cancel,
  resume) on the shared state machine; see [Sale module](modules/sale.md).
  No invoice, payment or stock movement yet.

### Partially usable

- [~] `organization`: Minimal service and ID lookup are available, but no true
  business CRUD API is exposed.
- [~] `member`: Present in IAM through `organizationMemberships` and
  `MemberRole`, but there is no dedicated service or management API.

### Not yet industrialized as an autonomous business component

- [~] `price`: Catalog items have sale prices per price level and sale unit;
  there is no generic price component for other models (purchase prices,
  customer prices).
  - TODO: purchase prices are not a kind of `catalog_item_prices`. They belong
    to procurement, per supplier and item (supplier reference, minimum
    quantity, lead time, the supplier's currency), designed with `supplier`.
- [ ] `supplier`
- [ ] `procurement`
- [~] `order`: the sale covers the customer's order up to its confirmation;
  delivery, invoices and payments are later slices.
- [x] Stock-location business concept: Catalog exposes organization-scoped stock
  locations backed by Inventory's `InventoryLocation` adapter.

## Deferred: pricing

Catalog items have named sale prices per level and sale unit, chosen by the
seller. A reusable pricing component (price lists by customer or period,
quantity breaks, purchasing) will be designed only once the concrete sales and
purchasing requirements are clear.

## TODO: tax follow-ups

- [ ] Optional country packs (importable taxes and profiles) and a tax-regime
  guard (for example, no VAT under Benin's TPS) built on the tax `kind`. It
  waits for regulatory expertise and real users to validate it; the engine
  already takes these as data, so it needs no engine change.

## TODO: partners and flows

- [ ] Introduce `supplier`.
- [ ] Introduce `procurement`.
- [ ] Introduce `order`.
- [ ] Define business links: `supplier -> procurement`, `customer -> order`.
- [ ] Decide when these flows officially begin affecting Inventory and Pricing.

## TODO: organization currencies and exchange rates

- [ ] Define currency transitions as a migration to a new organization with
  new identifiers, an explicit opening-balance conversion, and closure of the
  previous organization. Do not rewrite historical rows in place.
- [ ] Use conversion at external boundaries: customer payments, refunds,
  supplier invoices, expenses, revenues, imports, and organization
  transitions.
- [ ] Allow foreign-currency payment only when the organization configuration
  permits it. Creating a second organization is reserved for a genuinely
  separate legal, accounting, or operational lifecycle.
- [ ] Add tests for same-currency operations, disabled conversion, fixed-rate
  conversion, inbound and outbound directions, rounding, rate validity, rate
  snapshots, historical reproducibility, and transition opening balances.

## Stock location

- [x] Use the neutral `stock location` business concept in Catalog, backed by
  Inventory's technical `InventoryLocation` adapter.
- [x] Keep the first version flat and organization-scoped; hierarchy can be
  introduced later if warehouse, shelf, van, or shop workflows require it.
- [x] Allow one optional primary address per stock location.
- [x] Add bundle stock operations against stock locations.
- [x] Add draft, complete, and cancel stock transfers between stock locations.
- [x] Add stock adjustments: correct the quantities of items in stock locations,
  as a count or as a difference, in one gesture with a reason.
- [ ] Write a spec for storage within a stock location, decided on 2026-12-22,
  before the spec below: it may change every current interaction with
  inventory. Goods leave from where they are stored (a shelf, a bay), not from
  an entry lot picked by hand, which is unrealistic for most users:
  - an outgoing operation names a storage spot; the application orders the
    lots within it (FIFO or FEFO). Lots stay in the background, for costs and
    expirations; whether lots and storage spots coexist everywhere is to be
    settled in the spec;
  - putting goods away or moving them between spots of the same location is
    not a transfer: no new lot, no cost change;
  - storage is a dimension of the stock, so inventory holds it, blocked goods
    included; catalog names the spots, as it names stock locations. The exact
    split is to be settled in the spec;
  - optional per stock location: without storage, everything works as today;
  - open question: flat spots with a free code (`A-03-2`) or a hierarchy
    (zone, aisle, shelf).
- [ ] Write a spec for the physical count, decided on 2026-12-23, beside the
  storage spec above and the
  [thresholds spec](../app-modules/inventory/docs/specs/thresholds-and-alerts.md):
  the three are linked, since goods are counted where they are stored and a low
  threshold is a reason to count. A count is a work: it is prepared, done by
  several people over hours or days, checked, and never moves the stock itself.
  Once validated, it creates one
  [stock adjustment](../app-modules/catalog/docs/specs/stock-adjustment.md) in
  the relative mode, each gap being what was counted minus what was expected
  when it was counted, so that sales made since are not counted twice.
- [ ] Write a spec for goods entering the system (a purchase, a first stock),
  with its own document and what the goods cost: price, charges, taxes. It is
  linked to `supplier`, `procurement` and the storage spec, since goods are put
  somewhere. Until then only a stock adjustment brings goods in through the API.
- [ ] Write a spec for goods leaving the system (loss, breakage, theft,
  destruction), decided on 2026-12-23: its own flow with its own document, as a
  purchase has, directly or at the end of a block. Until then a stock
  adjustment records these gaps, with its reason; it is meant for small
  corrections and must not become the place for everything.
- [ ] Write a catalog spec for the free block of stock, decided on 2026-12-22: a
  block with a reason and justification (quality check, damage, recall, a
  return to inspect), ending in a release, a loss or another outcome; and
  blocking at once the expired lots of chosen stock locations, the way to keep
  them from being sold, since an outgoing movement never skips a lot. Inventory
  only moves stock: these documents belong to catalog, beside transfers and
  bundle operations, under the who and when rule.

## Already identified in the code

- [ ] A sale blocks goods per lot, not per line. When a ready fulfillment, or one of
  two lines selling the same item in different units, names its lots, another
  gesture of the sale in that warehouse may take or free them first, and the one
  that named them runs short. Such gestures should leave the lots named elsewhere
  for last. Until then, deliver first what names its lots.
- [ ] A line delivered while its item tracked no stock has no source. Once the item
  tracks its stock and goods are owed again, `change_sources` asks to cover the
  whole line, and blocks as much, instead of only what is still owed.
- [ ] `product`: add category filtering.
- [ ] `product variant`: define the sales/order integration that will trigger
  Inventory movements.
- [ ] `unit`: cover safe deletion of groups and units that are already in use.
- [ ] `inventory`: add the business events planned in `plan.md`.
- [ ] `inventory`: settle with fulfillment how an adjustment touches blocked
  goods. Today a count below the blocked quantity of an item and location is
  refused (`AdjustmentBelowBlockedException`, naming the references holding
  them), so goods broken, lost or stolen while set aside for a sale cannot be
  recorded until the sale releases them. Decide which reference loses the
  goods when several block the same item and location (the most recent block,
  a share each, a choice by the user), how the adjustment lowers their blocks
  in the same transaction, and how the reference learns it, such as an event
  the sale listens to, so it can tell the customer, reorder or refund; until
  then the user releases the goods from the sale before counting.
- [ ] `inventory`: decide whether transfer distribution must be specified by the
  user.
- [ ] `iam`: complete what is needed beyond pure authentication if
  `user/member/role/permission` are to become a full application domain.

## Important points

- Global activity logging.

## Deferred technical follow-ups

- [ ] Run the PostgreSQL concurrency scenario for label creation and
  synchronization.
- [ ] Implement backend-controlled field selection for response shapes,
  including resource serialization and required relation dependencies.
- [ ] Audit all migrations together and formalize the tenant-aware foreign-key
  convention: use composite `organization_id` plus identifier constraints
  where cross-tenant references must be impossible, and replace verbose or
  redundant definitions with equivalent project-standard helpers where safe.
- [x] Define a rule for bounded child collections: `config/child-limits.php`
  caps the children of a parent, enforced by PostgreSQL triggers on every write
  path; see [Shared module](modules/shared.md#transaction-locks-and-child-limits).
- [ ] devrais je laisser les models passer entre differentes packages pour les
  relations eloquent et qu'est ce qui est autorisé à passer
- [ ] prendre le temps de faire les tests d'architecture a partir des rules
- [ ] Define a test structure template. Every test of a failure checks its
  kind: a developer mistake (unknown key, missing registration, wrong setup)
  must be a `LogicException` answering 500 and failing tests, never an
  `AssertionException` rendered to the client as a 422. Known case:
  `FeatureException::notRegistered` and the other registry errors in billing.
- [ ] Make the parallel test run reliable: some IAM authentication tests and
  `ChildLimitTriggersTest` fail only when run in parallel, through state the
  processes share (synced triggers, cooldown cache).
- [ ] Profile the slow integration tests: the full suite takes about 21
  minutes on 8 processes (90 minutes of test time); IAM, library and billing
  integration tests take around 10 s each, likely in their per-test setup.
