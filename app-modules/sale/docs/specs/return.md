# Sale Return Specification

Goal: record the goods of a sale that come back after a delivery done right,
in `bill_and_hold` and `progress_billing`, then in `counter`.

Date: 2026-12-23. Status: to review, nothing is built.

Section 1 is settled. Sections 2 to 7 are a proposal built on it. Section 8
lists what is still open.

## 1. Settled

- A return is not the cancellation of a fulfillment, which erases a delivery
  recorded by mistake, nor a loss on the way, known at the handover
  ([fulfillment spec](fulfillment.md), sections 6 and 6b).
- **A return belongs to the sale, not to one fulfillment.** After three
  deliveries the customer may bring back, in one go, goods of all three. This
  replaces `Revocation.fulfillment_id` of `dossier-A3.pdf`.
- **What comes back is still owed to the customer.** `delivered_quantity` goes
  down, `left_to_deliver` goes up, and a normal fulfillment serves it again.
- Each line names the warehouse the goods come back to, which may differ from
  the one they left from.
- The one who records the return does not have to know which delivery the goods
  came from. The latest delivery is taken first, unless they name one.
- Goods come back at the cost they left at.
- The stock comes back through a plain `in` transaction. Inventory gains no
  partial reversal.
- In `bill_and_hold` the goods that came back are blocked again for the sale.
- Statuses are those of a delivery without `ready`: `draft` → `completed` →
  `cancelled`.
- The sale counts what already came back, and refuses to cancel a fulfillment
  some of whose goods did. Inventory only sees an `in`, so nothing else would
  stop the goods from entering twice.
- Cancelling a return whose goods were used since is refused by inventory, like
  a stock transfer (`reversal_stock_already_used`).
- The state of the goods (damaged, to inspect) is not part of a return.

## 2. What a return holds

- `sale_returns`: `sale_id`, `number` (`RT-{YEAR}-{SEQ}`), `status`, `reason`,
  the `in` transaction, and the who and when of each gesture (`created_by`,
  `completed_at` / `completed_by`, `cancelled_at` / `cancelled_by` with
  `cancellation_reason`).
- `sale_return_lines`: `sale_line_id`, `stock_location_id` (the warehouse the
  goods come back to), `quantity` in the line's base unit, sent and rendered
  whole in the unit sold in, an optional `fulfillment_id` when the delivery is
  known, and `total_cost` once completed.
- `sale_return_line_origins`, written at completion: the fulfillment line, the
  `out` movement, the quantity and the cost taken from it. This is what tells
  what already came back.

The model is `SaleReturn`: `Return` is a reserved word in PHP.

```json
{
  "reason": "Customer changed their mind",
  "lines": [
    { "sale_line_id": "…", "stock_location_id": "B", "quantity": 8 }
  ]
}
```

A line whose item tracks no stock has no warehouse and no origin movement: only
the counters move.

## 3. Origin and cost

An `out` writes one movement per lot, with its quantity, exact cost, lot
metadata, and the fulfillment line in its `metadata`. The origin is found there
at completion, under the sale's lock. The expiration date is read on the lot
itself, as a reversal does, since it may have been corrected after the goods
left:

1. Read the `out` movements of the sale's completed fulfillments.
2. Leave out what already came back in a completed return.
3. Take the latest delivery first, or only the one named.

A fulfillment line gives back at most its quantity, less what was lost on the
way, less what already came back.

Example, 8 come back:

| Delivery | Left | Comes back | Cost |
| --- | --- | --- | --- |
| Third | 5 at 150 | 5 | 750 |
| Second | 10 at 120 | 3 | 360 |
| First | 10 at 100 | 0 | 0 |
| Total | | 8 | 1 110 |

- When part of a movement comes back, its cost is split in proportion and
  rounded down; the last part takes what is left. All the parts together give
  back exactly what left. The product goes through `bcmath`, as `lostCost`
  does.
- An average over all deliveries was set aside: it is simpler, but loses the
  expiration dates.

**The missing piece.** `InventoryInterface` records and reverses transactions
but reads none, and the sale reaches inventory only through it. It needs one
read: the movements of a list of transactions of the organization, with the
current expiration date of their lots, in a fixed number of queries. The bundle
disassembly already builds an `in` from the cost of its `out` movements, but it
has just recorded them and holds them in hand.

## 4. Completing

In one database transaction:

1. One `in` transaction, reference `sale_return` / its id, one movement per
   origin, in the line's warehouse, with the origin's cost, currency,
   expiration date and lot metadata. The setting may have changed since the goods
   left: an item that expires now but left without a date comes back with
   `expiration_unknown: true`, and one that no longer expires without its date.
2. The counters and sources of the sale follow, by mode.
3. `is_fully_delivered` is set again.

| | `bill_and_hold` | `progress_billing` |
| --- | --- | --- |
| Goods | Blocked for the sale, on the new lots, in the warehouse they came back to | Free |
| Source they left from | `quantity` and `delivered_quantity` go down | Same; a source left with nothing goes |
| Source of the return warehouse | `quantity` goes up, created when missing | None |
| Serving again | A fulfillment from the line's sources; `change_sources` to take other goods | A fulfillment from any warehouse |

In `bill_and_hold` the sources still add up to the line's quantity, so it stays
wholly sourced.

Refused when the sale is not `active`, a line returns more than it delivered,
or inventory refuses the warehouse (inactive).

A `draft` moves nothing, holds no quantity, and is changed or deleted freely.
Its quantities are checked when it is written, and again at completion.

## 5. Cancelling

- `completed` → `cancelled`, with a reason, final: a return recorded by
  mistake. It releases what the sale blocked, reverses the `in`, and undoes
  the counters and sources.
- Refused by inventory when the goods were used since. The way out is to record
  a fulfillment of the same quantity: the sale owes them again, so it takes
  them out of the stock.
- Refused by the sale when the goods were served again since from other stock:
  the line would count more than it sold. The way out is to cancel that
  fulfillment first.
- A fulfillment some of whose goods came back is not cancelled. The way out is
  to cancel the return first.

## 6. Calls and permissions

Under `sales/{sale}/returns`, authorized on the sale, like fulfillments: list,
read, create and replace a draft, delete a draft, `complete`, `cancel`.
Permissions: `sale_sale.create_return`, `update_return`, `delete_return`,
`complete_return`, `cancel_return`; reading is `sale_sale.view`.

## 7. `counter`

The wish: a `counter` sale whose goods come back becomes `bill_and_hold`, so no
rule is written for `counter`.

- A confirmed `counter` sale already looks like a `bill_and_hold` one wholly
  delivered: sources written by the seller, one `completed` fulfillment, an
  `out` under the sale's reference, one invoice due at confirmation.
- Completing its first return changes its mode, and `sale_transitions` keeps
  the trace.
- Its first `out` did not take blocked goods, so reversing it leaves them free.
  Cancelling that fulfillment once the sale is `bill_and_hold` must block them
  itself.

## 8. Open

- Is `reason` required, as when rejecting a sale, or optional?
- Goods lost on the way: the lots they came from are not known, and `lost_cost`
  is an average of the line. When the line took several lots, the cost lost and
  the cost that came back may not add up to the cost that left.
- A `bill_and_hold` source that names its lots (`stock_ids`): do the new lots
  join the list?
- A line has at most 20 sources, so coming back to one more warehouse is
  refused. Is it enough to say so and ask for another warehouse?
- Cancelling a `bill_and_hold` return after `change_sources` released its
  goods: what is left to release has to be worked out.

## 9. Out of scope

- Money: credit notes and refunds. In `bill_and_hold` the single invoice does
  not change, since the goods are still owed. In `progress_billing`, serving
  again will create an invoice again, so the return will need a credit note
  once invoices exist.
- The customer giving up what came back: the correction of the sale (reducing,
  raising or exchanging a line), the next step in the roadmap.
- One return for goods of several sales.

## 10. Steps

1. Inventory: read the movements of transactions through `InventoryInterface`.
2. Returns in `progress_billing`: draft, completion with origin and cost,
   cancellation, and the guard on cancelling a fulfillment.
3. `bill_and_hold`: blocking again, and its sources.
4. `counter` becoming `bill_and_hold`.
