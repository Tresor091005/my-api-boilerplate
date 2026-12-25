# Reading stock and history

`InventoryQueryService` provides read paths for current stock, valuation, lot selection, expiring stock, movements, and the transaction ledger. The HTTP controllers expose the same capabilities as API resources and cursor-paginated collections.

## Current stock

- `getItemStock($item)`: total remaining quantity for an item, broken down by location;
- `getLocationStock($location)`: remaining quantity for every item in a location;
- `listSummary($filters)`: paginated item/location quantity summary;
- `listExpiring($filters)`: paginated lots expiring within a number of days.

```php
$stock = $queries->getItemStock($inventoryItem);
```

Lot reads include the stock ID, original quantity, `remaining` (available to move), `blocked` (set aside for references), `on_hand` (both, the goods physically there), base-unit cost, `total_cost` (what the whole lot cost at its entry), `on_hand_cost` (what the goods on hand are worth), currency, expiration, creation date, and metadata. `has_remaining` keeps the lots with goods available or the ones without; `has_on_hand` the lots with goods there, blocked or not, or the empty ones. `expiration_unknown=1` keeps the lots of expirable items that have no date, which `expiring_within_days` cannot show; each lot also says it in `expiration_unknown`, and `days_remaining` is `null` for an item that does not expire. `GET /stocks?sort_by=deduction` lists the open lots grouped by item, then location, each group in the order an outgoing movement takes it: by expiration for an item that expires (FEFO), unknown dates last, by entry otherwise (FIFO); a manual item is shown in the same order. A picking screen reads it to fill `stock_ids`.

## Quantity and value summary

`listSummary($filters)` returns one row per item/location pair. Each row combines
the current quantity with its total value and functional currency, so consumers
do not need to join separate quantity and value projections.

Each row gives `remaining`, `blocked`, and `on_hand`; the value is that of the goods on hand, the sum of their lots' `on_hand_cost`. Values are converted from persisted minor units
into the organization's functional currency display amount. Inventory does not
aggregate different currencies together because internal stock costs are
normalized at the inbound boundary.

## Average cost

`InventoryInterface::averageCosts($locationId, $currencyCode, $quantities)` gives another module what quantities of items are worth at the average cost of their goods on hand in a location, blocked or not, in minor units: 0 for an item that has none there. The average is applied to the whole quantity and rounded down once, since a base unit alone, such as a milligram, may be worth less than a minor unit.

## History

- `paginateMovements($filters)`: movements, optionally filtered by item, location, type, date, business reference, transaction, or stock lot;
- `paginateTransactions($filters)`: transaction ledger;
- `retrieveTransaction($transaction)`: one transaction of the active organization, without relations; the HTTP response loads the includes the client selects.

Movement filters support date ranges, type (`in`, `out`, `block`, `release`), business reference, transaction (`transaction_id`), and stock lot (`stock_id`). An included `movements` list renders at most 100 movements per stock or transaction; these two filters page through all of them. Transaction filters support IDs, reference type/IDs, transaction type, sorting, and cursors.

`InventoryInterface::movementsOf($transactionIds)` gives another module the movements of its own transactions, one per lot touched and in the order they were recorded, with the cost breakdown each took. The lot (`stock`) and the `item` come with it: the lot's expiration date may have been corrected since the movement kept it, and the item may no longer track its stock or expire.

`InventoryInterface::blockedQuantities($referenceType, $referenceId, $stockIds)` tells how much one reference has blocked of each of these lots, in base units, and leaves out those it holds nothing of. A lot's own `blocked` adds up every reference.

## HTTP endpoints

All package routes use the `/v1/inventory` prefix. Stocks, movements and transactions answer through [response selection](../../../docs/api/response-selection.md) (`?fields=`, `?include=`); the summary read returns computed rows. The two stock reads give the state of the stock: lots, and totals per item and location:

| Method | Endpoint | Read |
|---|---|---|
| GET | `/movements` | Movement history, optionally filtered by item, location, transaction or stock lot |
| GET | `/stocks/summary` | Global item/location summary |
| GET | `/stocks` | Lots; `has_remaining`, `has_on_hand`, `expiring_within_days`, `expiration_unknown`, and `sort_by=deduction` |
| GET | `/transactions` | List transactions |
| GET | `/transactions/{transaction}` | Retrieve one transaction |

The host application remains responsible for adding its tenant and business authorization boundary around package-generic routes.
