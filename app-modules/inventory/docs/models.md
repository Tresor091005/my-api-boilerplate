# Models and resources

The module stores inventory records separately from the application's business models. Polymorphic links let the same inventory engine work with products, variants, warehouses, stores, vans, or any other model that implements the relevant contract.

## Inventory item

`InventoryItem` links to the application model through `itemable_type` and `itemable_id`. Important fields are:

- `sku`: optional operational identifier;
- `base_unit_code`: unit used for internal quantities and costing;
- `deduction_strategy`: default FIFO, FEFO, or manual strategy;
- `is_expirable`: whether its lots expire; a new inbound lot then needs its expiration date, or `expiration_unknown: true`;
- `stock_tracking_enabled`: whether the item can participate in new stock
  movements.

When no item strategy is configured, expirable items default to FEFO and non-expirable items default to FIFO. FIFO is not valid for expirable items, and FEFO is not valid for non-expirable items.

`is_expirable` changes freely, whatever stock the item holds. Lots never lose
their date, and no transaction or movement is created:

- an item that starts expiring: its lots without a date have an unknown
  expiration, to complete later;
- an item that stops expiring: its lots keep their dates, but nothing reads them
  anymore. They count again if the item expires again.

An unknown expiration is a lot without `expiration_date` whose item expires.
Such lots leave after the dated ones. An expired lot leaves like any other, and
first since its date is the nearest: inventory never skips a lot. Block the goods
that must not leave.

The inventoryable application model supplies getSku(), getUnitGroupId(), and
the persisted organization_id attribute. Catalog uses CatalogItem as that
application model for product variant inventory.

## Inventory location

`InventoryLocation` links to the application model through `external_type` and
`external_id`. Important fields are `is_active`, the polymorphic link, and its
related stocks and movements. An inactive location cannot participate in new
movements, but its historical stock and movement records remain queryable. What
a reference blocked there before stays its own to settle: a `release` and an
`out` movement with `is_from_blocked` are still accepted, nothing else is.

The application model supplies a persisted `organization_id` attribute.

The item and location integration traits expose only the tenant-scoped
polymorphic InventoryItem or InventoryLocation relation. Stocks, summaries,
and movements remain owned by those Inventory models and are accessed through
them or through the dedicated read endpoints.
Every joined inventory table applies its own qualified
`organization_id` constraint.

## Inventory stock

`InventoryStock` is a physical lot. Important fields are:

- `item_id` and `location_id`;
- `quantity`, `remaining` and `blocked`, stored in the item's base unit, with `on_hand`, a column the database computes as `remaining + blocked`;
- `base_unit_code` and `unit_cost`, what one base unit cost at the entry, for reading;
- `total_cost`, what the whole lot cost at its entry, and `cost_breakdown`, the parts it is made of ([movements](movements.md#incoming-stock)), neither changed afterwards;
- `on_hand_cost`, what the goods still there, blocked or not, are worth: `total_cost` less the cost of the lot's outgoing movements;
- `currency_code` (the organization's functional currency) and `expiration_date`, with `expiration_changed_at` and `expiration_changed_by` once someone completed or corrected it;
- optional `exchange_metadata`, preserving the conversion snapshot for an
  inbound cost supplied in another enabled currency;
- mutable `metadata`.

Stock metadata and expiration are updated through their own [PATCH endpoints](stock-metadata.md). Quantity and cost are changed only by transactions.

`InventoryStockBlock` records, per lot and reference (`reference_type`, `reference_id`), the quantity that reference has blocked; a lot's `blocked` is their sum.

## Inventory movement

`InventoryMovement` is one persisted stock event. It records its `movement_type`, transaction, item, stock, location, quantity, `base_unit_code`, exact `total_cost`, the piece of the lot's `cost_breakdown` an outgoing movement took, functional currency, expiration, optional `metadata`, optional transfer `link_id`, `is_from_blocked` for an outgoing movement taking blocked goods, outbound `stock_metadata_snapshot`, and optional `exchange_metadata` conversion snapshot. Inventory stocks and movements always store quantities in the ratio-1 base unit and costs in the organization's functional currency. The transaction input keeps `unit_code` because callers may submit another unit from the same group.

## Inventory transaction

`InventoryTransaction` groups movements and records the `idempotency_key`, `payload_hash`, optional business `reference_type`/`reference_id`, `transaction_type`, optional `metadata`, and optional `reversal_of_transaction_id`.

API resources expose these persisted fields. Related inventory records, units and currencies render only when the client selects them with `?include=`.
