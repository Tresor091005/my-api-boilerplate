# Sale Fulfillment Specification

Goal: take the goods of a sale out of the stock in its three modes, rebuilding
the `fulfillment` branch commit `cb8bd83b` on what `main` now offers (inventory
stock blocks, all shortages at once, `previewTransaction`).

Date: 2026-12-18, revised 2026-12-21

## 1. Decisions

- Where the goods leave from is part of the sale, written by the seller on the
  draft, not given by the cashier at confirmation. An approved sale is locked
  and carries everything confirmation needs (`docs/modules/sale.md`, "Gestures
  and actors").
- A sale line stays commercial (price, discount, taxes, invoice). Its
  logistics live in child tables, so one line can leave from several
  warehouses without being split.
- A line's sources are a commitment: what leaves (`counter`) or what is set
  aside (`bill_and_hold`), and in every mode what actually left. A wish is
  never a source: in `progress_billing` the seller's proposal lives apart, as
  preferred sources.
- Setting goods aside is an inventory `block` with the sale as reference, on
  the warehouse itself. No customer hold location, no transfer, no
  `sale_holds`: the commit `9c8d7527` and those parts of `cb8bd83b` are
  dropped.
- Stock checks go through `InventoryInterface::previewTransaction` and its
  list of shortages; `stockAvailability` is dropped.
- Cancelling a sale that moved stock is out of scope until returns,
  replacements and invoicing are designed. Cancelling a completed fulfillment
  recorded by mistake is in (section 6, decided on 2026-12-22).
- Permissions are the only actor boundary, as everywhere in the sale module.

## 2. Sources of a sale line

Table `sale_line_sources`, one row per line and warehouse:

| Column | Meaning |
| --- | --- |
| `sale_line_id` | The line. |
| `stock_location_id` | A warehouse of the organization, active. |
| `quantity` | Stored in the line's base unit like `sale_lines.quantity`; sent and rendered whole in the unit the line is sold in. |
| `delivered_quantity` | What completed fulfillments took from this source, same unit; `0 <= delivered_quantity <= quantity`. |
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
- Since 2026-12-25, a confirmed line keeps whether its item tracked its stock
  (`is_stock_tracked`), as it keeps its price and its tax. It moves stock only if the
  item did then and still does, so an item changed since never makes a sale under
  way change its rules. An item stops being tracked only when none is left, so no
  sale holds any at that time.
- Without `stock_ids`, inventory takes the lots by the item's strategy (FEFO
  for an item that expires, FIFO otherwise; inventory refuses the other
  pairing, so no `strategy` field). With `stock_ids`, the movement is `manual`
  on those lots, which must be of that item in that warehouse (inventory
  checks it).
- By mode:
  - `counter`, `bill_and_hold`: written by the seller with the draft (create
    and replace); every tracked line has sources adding up to its quantity, at
    the latest at validation.
  - `progress_billing`: never written by the seller; `sources` on a line is
    refused. Each completed fulfillment adds what it took to the line's source
    for that warehouse, creating it when needed, so `quantity` and
    `delivered_quantity` are always equal and the line's sources are the real
    record of where its goods left from.
- A completed fulfillment raises `delivered_quantity` on the source of its
  warehouse, in every mode.
- Rendered with the line (`include=lines.sources`).

### Preferred sources (`progress_billing`)

Table `sale_line_preferred_sources`: same shape as the sources without
`delivered_quantity` (line, warehouse, quantity, optional `stock_ids`).

- Written with the draft as `preferred_sources` on a line, in
  `progress_billing` only; refused in the other modes.
- Optional, may cover part of the line, never more than its quantity.
- A wish only: no stock check, nothing blocked, nothing binding. A new
  fulfillment may start from them (preferred quantity less what that source
  already delivered); the fulfillment's own lines decide.
- Rendered with the line (`include=lines.preferredSources`).

### Stock check

- At validation, for `counter` and `bill_and_hold`, one `previewTransaction`
  with one movement per source (an `out` for `counter`, a `block` for
  `bill_and_hold`). Its shortages come back naming the line, the warehouse,
  what is asked and what is there, in the unit sold in, mapped through
  `errorKeyMap` to `lines.*.sources.*`.
- At confirmation the real transaction runs, so a stock that moved since
  validation refuses the confirmation and nothing moves.
- No check on the draft, and none on preferred sources.

## 3. Changing the sources of a validated sale

- `PUT sales/{sale}/sources`, permission `sale_sale.change_sources`. It
  replaces the sources of the lines sent, all at once, and touches nothing
  else: prices, quantities and customer stay, so the sale keeps its approval.
- `counter` and `bill_and_hold` only. In `progress_billing` it is refused:
  sources there are only what left, and where goods leave is decided on each
  fulfillment.
- Same rules and same stock check as at validation.
- Recorded in `sale_transitions` (event `change_sources`).
- Allowed while the sale is `waiting_approval` or `approved`, and on an
  `active` `bill_and_hold` sale for what is not delivered yet:
  - a line is sent whole, its new sources still adding up to its quantity;
  - what a source delivered or a `ready` fulfillment holds there is never
    touched: such a source stays, with a quantity at least that much, and
    keeps its `delivered_quantity`; only the free part moves between
    warehouses or lots, and what ready fulfillments hold stays blocked as it
    is;
  - in one database transaction, the free part the sale blocks is released
    and the free part of every new source blocked, so the whole replacement
    holds or nothing changes.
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
  line keeps its `total_cost`, and the sale line's source for its warehouse
  gets the quantity added to `delivered_quantity`.
- Only a `draft` is changed or deleted.
- A fulfillment never takes more than is left to deliver on a line: the line's
  quantity less what completed and ready fulfillments hold.
- A line renders `delivered_quantity` (kept on `sale_lines`, raised at
  completion) and `left_to_deliver`, in the unit sold in. The sale keeps
  `is_fully_delivered`, set at each completion, a filter of the sale list.
- Routes under `sales/{sale}/fulfillments`: list, read, create and replace a
  draft, delete a draft, `ready`, `unready` (back to draft), `complete`,
  `cancel`.
  Authorized on the sale: `sale_sale.create_fulfillment`, `update_fulfillment`,
  `delete_fulfillment`, `prepare_fulfillment` (ready and unready),
  `complete_fulfillment` and `cancel_fulfillment`; reading is
  `sale_sale.view`.

## 5. By mode

| Mode | At confirmation | Afterwards |
| --- | --- | --- |
| `counter` | One `completed` fulfillment from the sale's sources, one `out` transaction; every source fully delivered. Untracked lines are delivered whole, with no warehouse. | Nothing. |
| `bill_and_hold` | One `block` transaction from the sale's sources, reference `sale_sale` / the sale's id. | Fulfillments take from the line's sources; `ready` blocks nothing more, `completed` is an `out` with `is_from_blocked` under the sale's reference. |
| `progress_billing` | Nothing moves. | Fulfillments from any warehouse: `ready` blocks, `completed` takes the blocked goods out and writes the line's sources. |

Inventory blocks per sale, not per line: two lines of one item in one
warehouse share their blocks. The sale's sources keep the per-line and
per-warehouse account (`quantity`, `delivered_quantity`), so this does not
matter.

### Matrix

| | `counter` | `bill_and_hold` | `progress_billing` |
| --- | --- | --- | --- |
| Sale sources | Seller, required, whole line | Seller, required, whole line | Written by completed fulfillments only |
| Their role | Where the stock leaves at confirmation | What is blocked at confirmation, then delivered | Where the stock left |
| Preferred sources | Refused | Refused | Optional wish, partial allowed |
| Check at validation | Preview of an `out` | Preview of a `block` | None |
| At confirmation | `out`, one `completed` fulfillment created from the sources | `block`, reference the sale | Nothing |
| Blocked by the sale | Never | From confirmation to delivery | Never |
| Fulfillment sources | No manual fulfillment | A source of the line (warehouse, its lots) | Any active warehouse, optional lots |
| Fulfillment `draft` | — | Nothing moves | Nothing moves |
| Fulfillment `ready` | — | Nothing moves: the sale already blocks it, and the lots named are checked | `block`, reference the fulfillment |
| `ready` back to `draft` | — | Nothing | `release`, reference the fulfillment |
| Fulfillment `completed` | Done at confirmation | `out` with `is_from_blocked`, reference the sale; source's `delivered_quantity` raised | `out` with `is_from_blocked`, reference the fulfillment; source created or raised |
| Cap of a fulfillment line | — | Source's `quantity - delivered_quantity`, less what ready fulfillments hold on it | What is left to deliver on the line |
| `change_sources` | Before confirmation | Before confirmation, then on the part neither delivered nor held by a ready fulfillment (release, then block) | Refused: decided on each fulfillment |
| `cancel` refused when | Confirmed (stock left) | Confirmed (stock blocked) | A fulfillment is `ready` or `completed` |

Who blocks: the sale in `bill_and_hold`, from confirmation; the fulfillment in
`progress_billing`, at `ready`; nobody in `counter`, where the stock leaves at
once.

Settled:

- In `bill_and_hold`, a `ready` fulfillment does not move the sale's block to
  itself. Two `ready` fulfillments aiming at the same blocked goods are kept
  apart by the cap on each source, and in the worst case inventory refuses the
  second `completed`, since the sale's block is short: no goods leave twice.
- Since 2026-12-25, a lot a `ready` fulfillment names in `bill_and_hold` is left
  to it: another fulfillment, `change_sources` or the cancellation of a return
  takes other goods of the warehouse. A fulfillment is not made `ready` on a lot
  the sale does not hold, or that another `ready` one already counts on
  (`stock_short`). Lots named in common are shared out in the order the
  fulfillments were made `ready`, each taking its own in the order it names them.
  In `progress_billing` nothing was needed: each fulfillment blocks its own goods.
- In `progress_billing`, the seller's proposal is a preferred source, never a
  source; sources only record what left.

## 6. Cancelling

- `cancel` is refused as soon as the sale moved stock: anything blocked
  (`bill_and_hold` confirmed), or any `ready` or `completed` fulfillment.
- `completed → cancelled` erases a fulfillment recorded by mistake: the
  customer never received the goods. A return is the other case, a delivery
  done right whose goods came back; once returns exist, a fulfillment that had
  one can no longer be cancelled.
  - It needs `cancel_fulfillment` and a `reason`, kept with `cancelled_at` and
    `cancelled_by`. The fulfillment keeps its number and lines; it is final.
  - Its `out` is reversed: the goods come back at their cost in a new lot of
    the same warehouse. Taken from goods the sale blocked (`bill_and_hold`),
    they are blocked again for the sale; taken from goods the fulfillment
    blocked (`progress_billing`), they are released right after.
  - Lines and sources stop counting them; a `progress_billing` source left
    with nothing goes. `is_fully_delivered` is set again.
  - The fulfillment a `counter` sale records at confirmation is not cancelled:
    what comes back is a return. Once a return made the sale `bill_and_hold`,
    that fulfillment is cancelled like any other: its goods were never blocked, so
    they are blocked then.
  - A warehouse closed since refuses the goods back, and the sale says so
    before inventory, since the request names no line: reactivate it to
    cancel.

## 6b. Losses on the way

Decided on 2026-12-22. Goods left the stock and never reached the customer,
and they do not come back. They are known at the handover, so `complete`
declares them; what the customer finds wrong afterwards is a return.

- `complete` takes optional `losses` (`fulfillment_line_id`, `quantity` in the
  unit sold in, never more than the line, and since 2026-12-25 an optional
  `stock_id`, one loss per lot) and a `loss_reason`, required with them. No other
  permission than `complete_fulfillment`.
- The fulfillment line keeps `lost_quantity`, `lost_cost` and
  `held_again_quantity`; the fulfillment keeps `loss_reason`. The cost is the real
  one of the lots lost: those named, or else the last units out
  ([return spec](return.md), section 4).
- The `out` still takes every good, since all left. The sale counts as
  delivered only what arrived, and owes the rest again; `is_fully_delivered`
  follows.
- `bill_and_hold`: the sale held its goods, so it holds again for the sale, in
  the same warehouse, what is there now (`held_again_quantity`); what is not,
  or a closed warehouse, leaves the source, and the line is no longer wholly
  sourced until `change_sources` covers it.
- `progress_billing`: its sources record where goods left from, and these
  did, so the source keeps its quantity.
- `counter`: nothing travels, so nothing is lost on the way.
- Cancelling a fulfillment with losses undoes the whole handover: every good
  comes back (blocked again for a `bill_and_hold` sale); the sources get back
  what the loss took from them, but only what their line still lacks, since
  `change_sources` may have covered it since; the sale then releases, per
  warehouse, what it holds beyond what its sources still owe.
- Roadmap: the sale's correction (reducing, raising, exchanging a line).
  Returns are in their [own spec](return.md).
- Roadmap: cancelling and correcting a sale that moved stock, with returns and
  replacements, once invoicing exists.

## 7. Module boundaries

- The sale reaches inventory and catalog only through their interfaces. The
  commit read `StockLocation`, `InventoryItem` and inventory relations
  directly; the catalog, which owns the link between its items and
  warehouses and their inventory records, now answers
  `CatalogInterface::trackedInventoryItems` (the inventory item of each
  catalog item whose stock is tracked), `inventoryLocations` (the inventory
  location of each warehouse) and `activeInventoryLocations` (only the active
  ones).
- A draft, its sources and a draft or ready fulfillment refuse an inactive
  warehouse themselves, since no inventory transaction runs yet. Where one
  runs, the sale only translates the warehouses and lets inventory refuse an
  inactive one on the sale's field. Changing sources is such a gesture: a
  closed warehouse may keep what was delivered or is held there, and the sale
  can still hand over or release what it blocked in it, but blocks nothing new.
- Inventory transactions use the inventory location ids those interfaces
  return; their `errorKeyMap` points inventory's field errors at the sale's
  request fields.

## 8. Out of scope

- Payments: the rule that goods leave only once the required share is paid
  waits for collections.
- Invoices: `progress_billing` invoices a delivery when it is prepared; the
  `ready` status is where that invoice will be born.
- Returns and replacements.

## 9. Implementation shape

The modes differ on a few axes, so each mode is one class and the services
never branch on the mode:

```php
interface FulfillmentFlow
{
    public function sellerWritesSources(): bool;            // counter, bill_and_hold
    public function acceptsPreferredSources(): bool;        // progress_billing
    public function confirmationTransactionType(): ?TransactionType; // out, block, or null; previewed at validation
    public function deliversAtConfirmation(): bool;         // counter: one completed fulfillment
    public function holdsGoods(): bool;                     // bill_and_hold: what is not delivered stays blocked
    public function takesFulfillments(): bool;              // bill_and_hold, progress_billing
    public function fulfillmentsTakeFromSources(): bool;    // bill_and_hold: within each source's undelivered part
    public function blockReference(Sale $sale, Fulfillment $fulfillment): ?Model; // null when ready moves nothing
    public function outReference(Sale $sale, Fulfillment $fulfillment): Model;    // the sale or the fulfillment
    public function canChangeSources(Sale $sale): bool;     // status and mode
}
```

- `SaleMode::flow()` resolves the class once; `CounterFlow`,
  `BillAndHoldFlow` and `ProgressBillingFlow` hold the matrix above.
- Shared code does not know the mode: validating and storing sources and
  preferred sources, turning sources into inventory movements with an
  `errorKeyMap`, the preview at validation, numbering, the fulfillment state
  machine (`draft`, `ready`, `completed`) and its counters.
- Completion always upserts the line's source for the warehouse and raises
  its `delivered_quantity` (and its `quantity` when the row is new or the
  mode records only what left); the checks before have already refused a
  warehouse the mode does not allow. Each movement carries its fulfillment
  line's id in `metadata`, so each line keeps its own `total_cost`.
- The cancel guard needs no mode either: goods moved when a ready or completed
  fulfillment has a line with a warehouse, or when confirmation moves stock
  and a source still has an undelivered part (blocked).
- Confirmation asks the flow for its transaction; `ready` and `unready` ask it
  for a block reference and do nothing when there is none; `completed` asks it
  for the reference to take the blocked goods out under. The `counter`
  fulfillment created at confirmation goes through the same completion code.
- `change_sources` on an active `bill_and_hold` sale is the one gesture of its
  own (keep delivered and ready parts, release, then block the free parts, in
  one database transaction).

## 10. Steps

1. Sources on the sale: tables (sources with `delivered_quantity`, preferred
   sources), draft input, rules by mode, stock check at validation,
   `change_sources` before confirmation.
2. `counter`: delivery at confirmation.
3. Fulfillments (`draft`, `ready`, `completed`) for `progress_billing`,
   writing the line's sources on completion.
4. `bill_and_hold`: block at confirmation, fulfillments from the line's
   sources, `change_sources` on an active sale.
5. The guard on `cancel`.
