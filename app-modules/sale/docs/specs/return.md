# Sale Return Specification

Goal: record the goods of a sale that come back after a delivery done right.

Agreed on 2026-12-25.

## 1. An example

10 bags of rice are sold in `bill_and_hold` and delivered from warehouse B.

| Gesture | Delivered | Left to deliver | Stock |
| --- | --- | --- | --- |
| Everything is delivered | 10 | 0 | 10 leave B |
| **The customer brings back 3, put in B** | 7 | 3 | 3 enter B, blocked for the sale |
| A new fulfillment of 3 | 10 | 0 | 3 leave B |

In `progress_billing` it is the same, except that the 3 enter B free: that mode
blocks nothing for the sale.

## 2. The rules

- **What comes back is still owed to the customer**, and a normal fulfillment
  serves it again.
- **A return belongs to the sale, not to one fulfillment.** After three
  deliveries the customer may bring back, in one go, goods of all three. This
  replaces `Revocation.fulfillment_id` of `dossier-A3.pdf`.
- It is neither the cancellation of a fulfillment, which erases a delivery
  recorded by mistake, nor a loss on the way, known at the handover
  ([fulfillment spec](fulfillment.md), sections 6 and 6b).
- A return needs a reason.
- Goods come back at the cost they left at.
- Each line names the warehouse the goods come back to, which may differ from the
  one they left from.
- Nobody has to know which delivery the goods came from, nor which lot. Whoever
  knows may say it.
- Goods come back as sellable. Their state (damaged, to inspect) is not part of a
  return.
- Its statuses are `draft` → `completed` → `cancelled`. A draft moves nothing and
  holds no quantity; it is changed or deleted freely.

## 3. Writing a return

```json
{
  "reason": "Customer changed their mind",
  "lines": [
    { "sale_line_id": "…", "stock_location_id": "B", "quantity": 2, "fulfillment_id": "…", "stock_id": "…" },
    { "sale_line_id": "…", "stock_location_id": "B", "quantity": 5, "fulfillment_id": "…" },
    { "sale_line_id": "…", "stock_location_id": "B", "quantity": 3 }
  ]
}
```

| Field | Meaning |
| --- | --- |
| `quantity` | In the unit sold in, whole |
| `stock_location_id` | The warehouse the goods come back to; none for an item that tracks no stock |
| `fulfillment_id` | Optional: the delivery they came from |
| `stock_id` | Optional: the lot they came from, among those this delivery took. It needs `fulfillment_id` |

Goods of several deliveries or lots take one line each. Two lines alike are
refused.

**The lot named may not be the real one.** Only the lots the system recorded as
gone can be named, and whoever prepared the delivery may have picked others:

| | Lot of January | Lot of March |
| --- | --- | --- |
| The system recorded | 3 left | |
| Really picked | | 3 left |
| The customer brings back 1, dated March | Can be named | Refused |

The goods then come back on the January lot, at its cost, and the date of the new
lot is corrected with `PATCH inventory/stocks/{stock}/expiration`, which exists.
The quantities are right. The lots still on the shelves have been wrong since the
delivery, return or not, and a
[stock adjustment](../../../catalog/docs/specs/stock-adjustment.md) corrects them.

### What is stored

- `sale_returns`: `sale_id`, `number` (`RT-{YEAR}-{SEQ}`), `status`, `reason`, the
  `in` transaction, and the who and when of each gesture (`created_by`,
  `completed_at` / `completed_by`, `cancelled_at` / `cancelled_by` with
  `cancellation_reason`).
- `sale_return_lines`: the fields above, the quantity in the line's base unit, and
  `total_cost` once completed.
- `sale_return_line_origins`, written at completion: the fulfillment line, its
  `out` movement (none when no stock moved), the quantity and the cost taken from
  it, part by part. This is what tells what already came back.

The model is `SaleReturn`: `Return` is a reserved word in PHP.

## 4. Which goods come back, and at what cost

A delivery took its goods from one or more lots, and the stock kept, for each lot,
the quantity and the exact cost. Completing a return looks there:

1. Read what the completed fulfillments of the sale took, lot by lot.
2. Leave out what was lost on the way and what already came back in a completed
   return.
3. Serve the lines that name a lot, then those that name a delivery, then the
   others from the latest delivery first. Within a delivery, the last lot taken
   goes first.

Example, 8 come back and the line names no delivery:

| Delivery | Left | Comes back | Cost |
| --- | --- | --- | --- |
| Third | 5 at 150 | 5 | 750 |
| Second | 10 at 120 | 3 | 360 |
| First | 10 at 100 | 0 | 0 |
| Total | | 8 | 1 110 |

An average over all deliveries was set aside: it is simpler, but loses the
expiration dates.

**Part of a lot.** Its cost is cut by the
[proportional split](../../../shared/docs/specs/proportional-split.md), part by part
and component by component for a bundle. What is cut is always what is left, and a
cancelled return gives its share back, so all the returns together give back
exactly what left.

**Goods lost on the way** are taken from the same lots, at their real cost: the lot
the user names when they know it, otherwise the last units out. A loss names a lot
with an optional `stock_id`, one entry per lot, among those its line takes. What was
lost is kept lot by lot (`sale_fulfillment_line_losses`: movement, quantity, cost).
This replaces the average `lost_cost` kept before.

**When the tracking of the item changed since the delivery**, completion finds it out
by itself:

| When it left | When it comes back | What happens |
| --- | --- | --- |
| Tracked | Not tracked | Only the counters of the sale move |
| Not tracked | Tracked | Only the counters move: nothing left the stock, so there is no cost to come back at. A stock adjustment brings the goods in |

**Reading the lots.** The sale reaches inventory only through `InventoryInterface`:
`movementsOf` reads the movements of its transactions, with their cost breakdown and
their lots, whose expiration date may have been corrected since.

## 5. Completing

In one database transaction, under the sale's lock:

1. The goods enter the stock through a plain `in`: one movement per origin, in the
   warehouse of the line, with the origin's cost, currency, expiration date and lot
   metadata.
2. `delivered_quantity` goes down, `left_to_deliver` goes up, `is_fully_delivered`
   is set again.
3. The sources of the sale follow, by mode:

| | `bill_and_hold` | `progress_billing` |
| --- | --- | --- |
| Goods | Blocked for the sale, in the warehouse they came back to | Free |
| Source they left from | `quantity` and `delivered_quantity` go down | Same |
| Source of the warehouse they came back to | `quantity` goes up, created when missing | None |
| Serving again | A fulfillment from the line's sources; `change_sources` to take other goods | A fulfillment from any warehouse |

A source left with nothing goes. In `bill_and_hold` the sources still add up to the
line's quantity, and a source that names its lots (`stock_ids`) gets the new ones
too, as when a fulfillment is cancelled.

The expiration date is read on the lot, since it may have been corrected after the
goods left. When the item's setting changed meanwhile, an item that expires now but
left without a date comes back with an unknown date, and one that no longer expires
comes back without its date.

## 6. Cancelling

A return recorded by mistake is cancelled, with a reason, and this is final. The
stock and the counters end as they were before the return.

In `bill_and_hold` the seller may have changed the sources since. From the example,
with 20 free bags in A:

| | A | B |
| --- | --- | --- |
| Before the return | 20 free | 0 |
| 3 come back to B | 20 free | 3 blocked |
| The seller serves them from A instead | 17 free, 3 blocked | 3 free |
| The return is cancelled | 20 free | 0 |

So the sale frees what it holds beyond what it still owes, wherever that is now: the
lots that came back first, then the warehouse of the return, then the one holding
the most. What a ready fulfillment holds is never freed. Then the entry in B is
reversed.

When the very lots that came back are held by a ready fulfillment, or by another
line of the sale for the same item, the cancellation is refused: other goods of the
warehouse are not put in their place.

## 7. `counter`

A `counter` sale whose goods come back becomes `bill_and_hold`, so no rule is written
for `counter`.

- A confirmed `counter` sale already looks like a `bill_and_hold` one wholly
  delivered: sources written by the seller, one `completed` fulfillment, one invoice
  due at confirmation.
- The mode changes when its first return is completed, in the same operation, and
  `sale_transitions` keeps the trace (`change_mode`, from `active` to `active`). A
  draft changes nothing.
- Cancelling that return leaves it `bill_and_hold`, wholly delivered again.
- Its first fulfillment took goods that were not blocked, so reversing it leaves them
  free. Cancelling that fulfillment once the sale is `bill_and_hold` must block them.

## 8. What is refused

| Refused | Way out |
| --- | --- |
| A return on a sale that is not `active` | None: such a sale delivers nothing |
| More than the line delivered, or than the delivery or lot named has left to give back | Lower the quantity, or name another one |
| A lot the delivery named did not take | Leave the lot out |
| A warehouse that is inactive | Choose another one |
| `bill_and_hold` or `counter`: a warehouse that would be the line's 21st source (a line has 20 at most) | Choose one of the 20 |
| Cancelling a return whose goods left the stock since, or are blocked for something else | Record a fulfillment of the same quantity: the sale owes them again |
| Cancelling a return when the sale would then have delivered more than it sold, its ready fulfillments included | Cancel that fulfillment, or take it back to draft, first |
| Cancelling a return when a ready fulfillment, or another line of the sale, holds the lots that came back | Take that fulfillment back to draft, or change the sources of that line, first |
| Cancelling a fulfillment some of whose goods came back | Cancel the return first |

Quantities are checked when a draft is written, and again at completion.

## 9. Calls and permissions

Under `sales/{sale}/returns`, authorized on the sale, like fulfillments:

| Call | Permission |
| --- | --- |
| List, read | `sale_sale.view` |
| Create a draft | `sale_sale.create_return` |
| Replace a draft | `sale_sale.update_return` |
| Delete a draft | `sale_sale.delete_return` |
| `complete` | `sale_sale.complete_return` |
| `cancel` | `sale_sale.cancel_return` |

A return holds at most 250 lines, as a fulfillment does. Once completed, each line
shows its origins: delivery, lot, quantity, cost.

## 10. Out of scope

- **Money**: credit notes and refunds. In `bill_and_hold` the single invoice does not
  change, since the goods are still owed. In `progress_billing`, serving again will
  create an invoice again, so the return will need a credit note once invoices exist.
- **The customer who no longer wants the goods**: the correction of the sale, in the
  [roadmap](../../../../docs/roadmap.md). Until it exists, what they bring back to a
  `bill_and_hold` sale stays blocked for it, and a sale whose goods all came back is
  still not cancelled.
- One return for goods of several sales.

## 11. Steps

1. Inventory: read the movements of transactions. Built.
2. Losses on the way at the real cost of their lots. Built.
3. Returns in `progress_billing`: draft, completion, cancellation, and the guard on
   cancelling a fulfillment. Built.
4. Returns in `bill_and_hold`: blocking again, and the sources. Built.
5. `counter` becoming `bill_and_hold`. Built.
