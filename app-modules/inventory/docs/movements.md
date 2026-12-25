# Movements

Movements are grouped inside a transaction. The service supports incoming stock, outgoing stock, adjustments, transfers, and blocking stock for a reference.

## Incoming stock

An `IN` movement creates a new inventory stock lot. It accepts the quantity, total cost in a transaction currency, that currency's code, and optional `stock_metadata` used to populate the new lot. The organization must have enabled the currency and configured a directed exchange rate when it differs from the functional currency. The service stores the resulting stock cost in the functional currency and persists the conversion snapshot in `exchange_metadata`. An expirable item needs either `expiration_date` or `expiration_unknown: true`, so a forgotten date is never taken for an unknown one; a non-expirable item takes neither.

```php
$inventory->recordTransaction([
    'idempotency_key' => 'receipt-1001',
    'transaction_type' => 'in',
    'movements' => [[
        'item_id' => $itemId,
        'location_id' => $locationId,
        'quantity' => 20,
        'unit_code' => 'PCS',
        'total_cost' => 100.01,
        'currency_code' => 'USD',
        'expiration_date' => '2027-01-31',
        'metadata' => ['source' => 'supplier'],
        'stock_metadata' => ['batch' => 'LOT-20'],
    ]],
]);
```

`movement.metadata` describes the receipt event. `stock_metadata` describes the physical lot. They are stored independently. The service converts the input quantity to the item's base unit, keeps the converted total cost in minor units on the lot (`total_cost`), and derives `unit_cost` from it, rounded down. Converted quantities must be whole base units; the service rejects sub-base fractions before any stock mutation. A missing enabled currency or exchange rate rejects the transaction.

An entry may say what its cost is made of with `cost_breakdown`, a list of parts in minor units of its currency, each for the whole quantity:

```php
'total_cost' => '12.03',
'cost_breakdown' => [
    ['family' => 'base', 'amount' => 1003],
    ['family' => 'charge', 'code' => 'transport', 'amount' => 57],
    ['family' => 'non_recoverable_tax', 'code' => 'duty', 'amount' => 143, 'reference' => $taxId],
    ['family' => 'recoverable_tax', 'code' => 'VAT', 'amount' => 180],
],
```

- `family` is one of `CostFamily`; `code` and `reference` are free text the module carries without reading.
- Every family but `recoverable_tax` is counted: those parts must add up to `total_cost`, or the entry is refused.
- A part may be a component instead, `item_id`, `quantity` in one unit of the lot, and `parts` of its own.
- In another currency, the counted parts share the converted cost exactly, in their order; a recoverable tax is converted on its own.
- Without a breakdown, the whole cost is a single `base` part.

The breakdown is written once, at the entry. No endpoint shows or changes it.

## Outgoing stock

An `OUT` movement consumes existing stock lots. It does not create stock metadata and does not accept `stock_metadata` from the caller.

```php
$inventory->recordTransaction([
    'idempotency_key' => 'shipment-1001',
    'transaction_type' => 'out',
    'movements' => [[
        'item_id' => $itemId,
        'location_id' => $locationId,
        'quantity' => 3,
        'unit_code' => 'PCS',
        'strategy' => 'fefo',
    ]],
]);
```

The available strategies are `fifo` (default), `fefo`, and `manual`. Manual deduction requires `stock_ids`; the selected lots must provide the complete requested quantity. The movement stores its exact historical `total_cost` and captures the current lot metadata in `stock_metadata_snapshot`. An outgoing movement takes only a lot's `remaining`: goods blocked for a reference stay out of its reach.

Each part of the lot's cost leaves in proportion to the quantity, by the [proportional split](../../shared/docs/specs/proportional-split.md): what a unit cost cannot hold is spread over the exits, and once the lot is empty they add up to its `total_cost`, part by part. The movement keeps the piece it took in `cost_breakdown`, and the lot's `on_hand_cost` goes down by the movement's `total_cost`.

With `is_from_blocked: true`, the movement takes instead what the transaction's reference (`reference_type`, `reference_id`) has blocked on the item and location, in the same lot order, and lowers the lots' `blocked`. The cost follows the same rule. The movement records `is_from_blocked`.

## Adjustments

An adjustment quantity is the target final quantity at the item/location level, 0 included. Optional `expected_quantity`, in the same unit, is what the caller read before: when the goods on hand are no longer that many, the adjustment is refused with `AdjustmentStockChangedException`, so it never undoes what moved since.

For a positive adjustment, the service creates a new lot valued at the weighted average cost in the organization's functional currency, as a single `base` part. When nothing is on hand there is no average: the caller gives `total_cost` and `currency_code`, converted as for an entry, or the adjustment is refused with `AdjustmentAverageCostUnavailableException`. A cost given in any other case is refused. Optional `stock_metadata` is preserved.

```php
$inventory->recordTransaction([
    'idempotency_key' => 'count-increase-1001',
    'transaction_type' => 'adjustment',
    'movements' => [[
        'item_id' => $itemId,
        'location_id' => $locationId,
        'quantity' => 80,
        'unit_code' => 'PCS',
        'stock_metadata' => ['reason' => 'count correction'],
    ]],
]);
```

For a negative adjustment, `strategy` and `stock_ids` control which lots are consumed, and an item whose strategy is `manual` needs them; an increase does not. `stock_metadata` does not participate. If manually selected lots do not provide the required reduction, the whole transaction fails without a partial deduction.

The target is compared with the goods on hand (`on_hand`, blocked goods included), and the average cost of an increase is taken over them. An adjustment changes only what is not blocked: a target below the blocked quantity is refused with `AdjustmentBelowBlockedException`, whose context names the references holding the goods (`blocks`). They release them first.

## Transfers

A transfer moves stock from `location_id` to `to_location_id`:

```php
$inventory->recordTransaction([
    'idempotency_key' => 'transfer-order-1001',
    'transaction_type' => 'transfer',
    'movements' => [[
        'item_id' => $itemId,
        'location_id' => $sourceId,
        'to_location_id' => $destinationId,
        'quantity' => 60,
        'unit_code' => 'PCS',
        'strategy' => 'manual',
        'stock_ids' => [$stockId],
    ]],
]);
```

Every generated transfer route creates an `OUT` and an `IN` with the same internally generated UUID `link_id`. The destination lot inherits the source lot's metadata, currency, expiration, and the exact cost that left it, with its breakdown. Multiple routes can be represented in one transaction; each route receives its own `link_id`, making every generated transfer reversible.

The caller does not provide `type`, costs, currency, expiration, `stock_metadata`, or `link_id` for a transfer.

## Blocking stock

A `block` transaction sets goods aside for its reference, such as a sale whose goods stay with us until delivery. Each movement takes lots as an outgoing movement would (`strategy`, `stock_ids`) and moves the quantity from their `remaining` to their `blocked`; the lot, its cost and its expiration stay the same. Blocked goods are recorded per lot and reference in `inventory_stock_blocks`, and only a transaction of that same reference touches them:

- a `release` transaction gives the quantity back to the lots' `remaining`;
- an `out` movement with `is_from_blocked: true` takes it out of the stock.

Both still run in a location made inactive since, so a reference can settle what it holds there; no new goods are blocked in it.

```php
$inventory->recordTransaction([
    'idempotency_key' => 'sale-1001-block',
    'reference_type' => 'sale_sale',
    'reference_id' => $saleId,
    'transaction_type' => 'block',
    'movements' => [[
        'item_id' => $itemId,
        'location_id' => $locationId,
        'quantity' => 3,
        'unit_code' => 'PCS',
    ]],
]);
```

A release or a blocked deduction walks the reference's blocks in the movement's deduction order, or only the lots of `stock_ids` for a manual one; asking for more than the reference has blocked is a stock shortage marked `blocked`. `leave_blocked`, quantities in base units keyed by stock id, tells either one what it must leave blocked on some lots, such as those the reference has promised elsewhere: they count as not there. The caller does not provide `type`, costs, currency, expiration, or `stock_metadata` for a block or a release. Their movements, of type `block` and `release`, record the lot and its cost at `unit_cost`; the lot keeps its value and its breakdown.

