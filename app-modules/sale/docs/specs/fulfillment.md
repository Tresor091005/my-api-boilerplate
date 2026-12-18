# Sale Fulfillment Specification

Goal: take the goods of a sale out of the stock in its three modes, rebuilding
the `fulfillment` branch commit `cb8bd83b` on what `main` now offers (inventory
stock blocks, all shortages at once, `previewTransaction`).

Date: 2026-12-18

## 1. Decisions

- Where the goods leave from is part of the sale, written by the seller on the
  draft, not given by the cashier at confirmation. An approved sale is locked
  and carries everything confirmation needs (`docs/modules/sale.md`, "Gestures
  and actors").
- A sale line stays commercial (price, discount, taxes, invoice). Its
  logistics live in a child table, so one line can leave from several
  warehouses without being split.
- Setting goods aside is an inventory `block` with the sale as reference, on
  the warehouse itself. No customer hold location, no transfer, no
  `sale_holds`: the commit `9c8d7527` and those parts of `cb8bd83b` are
  dropped.
- Stock checks go through `InventoryInterface::previewTransaction` and its
  list of shortages; `stockAvailability` is dropped.
- Cancellation is out of scope: no cancelling of a sale that moved stock, no
  cancelling of a completed fulfillment, until returns, replacements and
  invoicing are designed.
- Permissions are the only actor boundary, as everywhere in the sale module.

## 2. Sources of a sale line

Table `sale_line_sources`, one row per line and warehouse:

| Column | Meaning |
| --- | --- |
| `sale_line_id` | The line. |
| `stock_location_id` | A warehouse of the organization, active. |
| `quantity` | Whole number, in the unit the line is sold in. |
| `stock_ids` | Optional JSON list of lots to take, in that order. |

```json
"lines": [{ "catalog_item_id": "…", "quantity": 10, "sources": [
    { "stock_location_id": "A", "quantity": 6, "stock_ids": ["lot-12", "lot-15"] },
    { "stock_location_id": "B", "quantity": 4 }
] }]
```

- Each warehouse once per line, at most 20 sources per line.
- A line whose item has no tracked stock has no source; a source on it is
  refused.
- Without `stock_ids`, inventory takes the lots by the item's strategy (FEFO
  for an item that expires, FIFO otherwise; inventory refuses the other
  pairing, so no `strategy` field). With `stock_ids`, the movement is `manual`
  on those lots, which must be of that item in that warehouse (inventory
  checks it).
- By mode:
  - `counter`, `bill_and_hold`: every tracked line has sources adding up to its
    quantity, at the latest at validation.
  - `progress_billing`: sources are optional and may cover part of the line;
    they are the proposal a fulfillment starts from.
- The sources are written with the draft (create and replace) and rendered
  with the line (`include=lines.sources`).

### Stock check

- At validation, for `counter` and `bill_and_hold`, one `previewTransaction`
  with one movement per source (an `out` for `counter`, a `block` for
  `bill_and_hold`). Its shortages come back naming the line, the warehouse,
  what is asked and what is there, in the unit sold in, mapped through
  `errorKeyMap` to `lines.*.sources.*`.
- At confirmation the real transaction runs, so a stock that moved since
  validation refuses the confirmation and nothing moves.
- No check on the draft.

## 3. Changing the sources of a validated sale

- `PUT sales/{sale}/sources`, permission `sale_sale.change_sources`. It
  replaces the sources of the lines sent, all at once, and touches nothing
  else: prices, quantities and customer stay, so the sale keeps its approval.
- Same rules and same stock check as at validation.
- Recorded in `sale_transitions` (event `change_sources`).
- Allowed while the sale is `waiting_approval` or `approved`, and on an
  `active` `bill_and_hold` sale for what is not delivered yet:
  - each line's new sources add up to what is left to deliver on it;
  - in one inventory transaction pair, everything the sale still blocks is
    released and the new combination blocked, so the whole replacement holds
    or nothing changes.
- Without the permission, the way is the existing one: reopen the sale to a
  draft.

## 4. Fulfillments

`sale_fulfillments` (numbered `FL-{YEAR}-{SEQ}`) with `sale_fulfillment_lines`
(line, warehouse, quantity in base unit, optional `stock_ids`, and once
completed `total_cost` in minor units). A fulfillment line takes its sources
the same way as a sale line.

Statuses:

| Status | Stock | Meaning |
| --- | --- | --- |
| `draft` | Nothing moves. | Being prepared; changed or deleted freely. |
| `ready` | Blocked, reference `sale_fulfillment` / its id. | Picked and waiting to be handed over; nobody else takes the goods. |
| `completed` | `out` with `is_from_blocked`, same reference. | Handed over. Never edited. |

- `draft` → `ready`: checks the sources and blocks them; a shortage refuses
  and nothing moves.
- `ready` → `draft`: releases the block.
- `ready` → `completed`: takes the blocked goods out; the fulfillment's id
  feeds the idempotency key, so completing twice never moves stock twice. Each
  line keeps its `total_cost`.
- Only a `draft` is changed or deleted.
- A fulfillment never takes more than is left to deliver on a line: the line's
  quantity less what completed and ready fulfillments hold.
- A line renders `delivered_quantity` and `left_to_deliver`, in the unit sold
  in.
- Routes under `sales/{sale}/fulfillments`: list, read, create and replace a
  draft, delete a draft, `ready`, `unready` (back to draft), `complete`.
  Permissions `sale_fulfillment.*` plus `prepare` and `complete`.

## 5. By mode

| Mode | At confirmation | Afterwards |
| --- | --- | --- |
| `counter` | One `completed` fulfillment from the sale's sources, one `out` transaction. Untracked lines are delivered whole, with no warehouse. | Nothing. |
| `bill_and_hold` | One `block` transaction from the sale's sources, reference `sale_sale` / the sale's id. | Fulfillments name the warehouse; `ready` blocks nothing more, `completed` is an `out` with `is_from_blocked` under the sale's reference, never more than the sale still blocks there. |
| `progress_billing` | Nothing moves. | Fulfillments from the warehouses: `ready` blocks, `completed` takes the blocked goods out. |

Inventory blocks per sale, not per line: two lines of one item in one
warehouse share their blocks. The sale keeps its own per-line counters, so
this does not matter.

### Matrix

| | `counter` | `bill_and_hold` | `progress_billing` |
| --- | --- | --- | --- |
| Sale sources | Required, whole line | Required, whole line | Optional, partial allowed |
| Their role | Where the stock leaves at confirmation | What is blocked at confirmation | A proposal fulfillments start from |
| Check at validation | Preview of an `out` | Preview of a `block` | None |
| At confirmation | `out`, one `completed` fulfillment created from the sources | `block`, reference the sale | Nothing |
| Blocked by the sale | Never | From confirmation to delivery | Never |
| Fulfillment sources | No manual fulfillment | Warehouse (and lots) among what the sale blocks | Any active warehouse, optional lots |
| Fulfillment `draft` | — | Nothing moves | Nothing moves |
| Fulfillment `ready` | — | Nothing moves: the sale already blocks it | `block`, reference the fulfillment |
| `ready` back to `draft` | — | Nothing | `release`, reference the fulfillment |
| Fulfillment `completed` | Done at confirmation | `out` with `is_from_blocked`, reference the sale | `out` with `is_from_blocked`, reference the fulfillment |
| Cap of a fulfillment | — | What the sale still blocks there, and what is left to deliver | What is left to deliver |
| `change_sources` | Before confirmation | Before confirmation, then on what is not delivered (release, then block) | Before confirmation, no stock effect |
| `cancel` refused when | Confirmed (stock left) | Confirmed (stock blocked) | A fulfillment is `ready` or `completed` |

Who blocks: the sale in `bill_and_hold`, from confirmation; the fulfillment in
`progress_billing`, at `ready`; nobody in `counter`, where the stock leaves at
once.

Settled:

- In `bill_and_hold`, a `ready` fulfillment does not move the sale's block to
  itself. Two `ready` fulfillments aiming at the same blocked goods are kept
  apart by the cap on what is left to deliver, and in the worst case inventory
  refuses the second `completed`, since the sale's block is short: no goods
  leave twice.
- In `progress_billing`, the sale's sources stay optional, as a proposal.

## 6. Cancelling

- `cancel` is refused as soon as the sale moved stock: anything blocked
  (`bill_and_hold` confirmed), or any `ready` or `completed` fulfillment.
- Roadmap: cancelling and correcting a sale that moved stock, with returns and
  replacements, once invoicing exists.

## 7. Module boundaries

- The sale reaches inventory and catalog only through their interfaces. The
  commit read `StockLocation`, `InventoryItem` and inventory relations
  directly; it needs instead, from the catalog, the inventory location of an
  active warehouse of the organization, and from inventory, whether an item
  tracks stock and its base unit.
- Inventory transactions use the inventory location ids those interfaces
  return; their `errorKeyMap` points inventory's field errors at the sale's
  request fields.

## 8. Out of scope

- Payments: the rule that goods leave only once the required share is paid
  waits for collections.
- Invoices: `progress_billing` invoices a delivery when it is prepared; the
  `ready` status is where that invoice will be born.
- Returns, replacements, cancelling a completed fulfillment.

## 9. Implementation shape

The modes differ on a few axes, so each mode is one class and the services
never branch on the mode:

```php
interface FulfillmentFlow
{
    public function sourcesCoverWholeLines(): bool;          // counter, bill_and_hold
    public function confirmationTransaction(Sale $sale): ?array;  // out, block, or null
    public function blockReference(Fulfillment $fulfillment): ?InventoryReference; // null when ready moves nothing
    public function outReference(Fulfillment $fulfillment): InventoryReference;    // the sale or the fulfillment
    public function sourceScope(Sale $sale): SourceScope;    // any warehouse, or what the sale blocks
    public function hasMovedStock(Sale $sale): bool;         // the cancel guard
}
```

- `SaleMode::flow()` resolves the class once; `CounterFlow`,
  `BillAndHoldFlow` and `ProgressBillingFlow` hold the matrix above.
- Shared code does not know the mode: validating and storing sources, turning
  sources into inventory movements with an `errorKeyMap`, the preview at
  validation, numbering, the fulfillment state machine (`draft`, `ready`,
  `completed`) and its counters.
- Confirmation asks the flow for its transaction; `ready` and `unready` ask it
  for a block reference and do nothing when there is none; `completed` asks it
  for the reference to take the blocked goods out under. The `counter`
  fulfillment created at confirmation goes through the same completion code.
- `change_sources` on an active `bill_and_hold` sale is the one gesture of its
  own (release, then block, in one database transaction).

## 10. Steps

1. Sources on the sale: table, draft input, rules by mode, stock check at
   validation, `change_sources` before confirmation.
2. `counter`: delivery at confirmation.
3. Fulfillments (`draft`, `ready`, `completed`) for `progress_billing`.
4. `bill_and_hold`: block at confirmation, fulfillments from the blocked
   goods, `change_sources` on an active sale.
5. The guard on `cancel`.
