# Cost Breakdown Specification

Goal: a lot knows what its cost is made of (the goods, the charges, the taxes),
keeps it exact through every exit, transfer and undoing, and the value of the
stock stays exact with it.

Date: 2026-12-23. Status: built. It rests on the
[proportional split](../../../shared/docs/specs/proportional-split.md) and comes
before the
[bundle stock tracking](../../../catalog/docs/specs/bundle-stock-tracking.md).

## 1. What a cost is made of

A lot's cost is a sum of parts. Each part has:

- a **family**, a fixed list that does not depend on any country or module, on
  which the code may rely:

  | Family | What | In the cost |
  | --- | --- | --- |
  | `base` | the price of the goods | yes |
  | `charge` | transport, handling, upkeep, insurance… | yes |
  | `non_recoverable_tax` | a customs duty, a tax that cannot be deducted | yes |
  | `recoverable_tax` | a deductible VAT, an advance such as the AIB in Benin | no |

- a **code**, free, often a country's own name (`AIB`, `transport`), and an
  optional **reference** (the id of a tax in the tax module). Inventory carries
  both without reading them.
- an **amount**, in minor units, for the **whole lot**, never per unit, so a
  part never has a remainder of its own.

The cost of the lot is the sum of its parts but `recoverable_tax`. A
recoverable tax is not a cost: it is deducted or given back, so it enters
neither the value of the stock nor a margin (IAS 2, SYSCOHADA). It is kept
for information, since a return to the supplier will have to settle it again.

A part may be a **component** holding parts of its own, as a bundle's lot does:
an item, and how many of it go into **one** unit of the lot (2 yoghurts per
bundle). Counted per unit, that quantity stays true through every exit and
transfer, while the amounts are split. A lot seen by family is then the sum of its
components, family by family: with yoghurts at base 600, charge 34,
non-recoverable tax 86 and sugar at base 50, the bundle reads base 650, charge
34, non-recoverable tax 86. That sum is computed when read, never stored: taking
the bundle apart needs to know which component gets what.

A lot without a breakdown (the stock of before, an upward adjustment) is a
single `base` part of its whole cost.

## 2. Where it is kept

- `inventory_stocks.cost_breakdown`, beside the user's `metadata` and apart from
  it. Only the application writes it, through `InventoryInterface`; no endpoint
  reads it in a way that could change it. What changes outside the interfaces
  today (a lot's expiration, its `metadata`) is volatile by design; the cost is
  not.
- `inventory_movements.cost_breakdown`: the piece of the lot an exit took, worked
  out once by the split rule.
- An entry that brings a breakdown must have its counted parts add up to the
  entry's total cost, or it is refused. Entered in another currency, the counted
  parts share the converted cost by the split rule, so they still make it; a
  recoverable tax is converted on its own. No endpoint enters stock today; the one
  to come will follow the same rule.

## 3. How it moves

- **An exit** (a sale, an `out`, a component taken by an assembly) takes its
  piece of each part by the split rule, from the lot's totals and what already
  left it. The exit costs the sum of its counted parts and records its piece on
  its movement.
  - What already left is `quantity − (remaining + blocked)`, read before the
    exit. `on_hand` is worked out by the database, so it is out of date on a lot
    already used earlier in the same transaction.
  - A lot with nothing left to take is skipped: it gives no movement, and the
    split refuses an empty piece.
- **A transfer** gives the destination lot the piece its exit took, as that lot's
  totals.
- **Undoing a whole exit** (the reversal of an `out`, a cancelled fulfillment)
  creates a lot whose breakdown is the movement's piece, copied. Nothing is
  computed.
- **Undoing part of an exit** (a partial return) applies the split rule to the
  movement's piece; the return document knows what already came back.
- **An upward adjustment** creates its lot at the average cost of the item at
  that location, as today, as a single `base` part: the average cost is kept,
  and no breakdown is made up for goods whose origin is not known. The stock
  count may revisit it, in the spec of stock outside sales.
- **A downward adjustment** is an exit like any other.
- **A block or a release** moves quantities between `remaining` and `blocked`,
  never `on_hand`: neither the cost nor the breakdown moves.

## 4. The lot's columns and the value of the stock

A lot's value used to be `on_hand × unit_cost + cost_remainder`, which assumed
the remainder left with the first exit. The split rule spreads it, so the
columns changed at the same time:

- `unit_cost` stays, for reading: what one unit cost at the entry.
- `total_cost` replaces `cost_remainder`: the exact cost of the lot at the
  entry, the sum of its counted parts. The split rule works on each part, never
  on that sum.
- `on_hand_cost` is added: the value of what is still there, blocked goods
  included. It is `total_cost` at the entry, and every exit takes its cost off
  it. To check it: `total_cost` less the cost of the lot's outgoing movements.

Everything that reads a value then sums `on_hand_cost`, with no split in a
query:

- `InventoryQueryService` (stock summaries): `SUM(on_hand_cost)`;
- `InventoryStockResource`: a lot shows `total_cost` and `on_hand_cost` under
  those names. `total_cost` used to be the value of what was left there;
- `InventoryService` (the average cost an upward adjustment takes):
  `SUM(on_hand_cost) / SUM(on_hand)`.

## 5. Example

A lot of 10 yoghurts enters with base 1003, charge `transport` 57,
non-recoverable tax 143 and recoverable tax `VAT` 180: its cost is 1203, its
`unit_cost` 120. A sale of 3, then a transfer of 4, then a sale of 3:

| Exit | base | transport | non-rec. tax | VAT (not counted) | Cost | `on_hand_cost` after |
| --- | --- | --- | --- | --- | --- | --- |
| Sale of 3 | 300 | 17 | 42 | 54 | 359 | 844 |
| Transfer of 4 | 402 | 22 | 58 | 72 | 482 | 362 |
| Sale of 3 | 301 | 18 | 43 | 54 | 362 | 0 |
| **Total** | **1003** | **57** | **143** | **180** | **1203** | |

The transferred lot starts with base 402, transport 22, non-recoverable tax 58
and VAT 72: 482 at a `unit_cost` of 120. Cancelling the first sale creates a lot
of 3 with base 300, transport 17, non-recoverable tax 42 and VAT 54, copied from
its movement.

## 6. What changes

- `InventoryService`: the exit, block, release and reversal paths; the cost of an
  exit comes from the split rule, no longer from `unit_cost` and the first-exit
  remainder; the transfer and the reversal carry the breakdown.
- `InventoryQueryService`, `InventoryValues`, `InventoryStockResource`: the value
  from `on_hand_cost`.
- `InventoryInterface`: an entry may bring a breakdown, checked against its
  total.
- Migrations rewritten (`migrate:fresh`, nothing to carry over): the lot's
  `total_cost`, `on_hand_cost` and `cost_breakdown`, the movement's
  `cost_breakdown`, and no more `cost_remainder`.
- Tests pinning the first-exit remainder: `OutTransactionTest`,
  `StockBlockTest` ("the first deduction of a lot carrying its cost
  remainder"), `ReversalTransactionTest`, `PreviewTransactionTest`,
  `AdjustmentTransactionTest`, `InventoryAggregateIntegrityTest`; the value
  reads in `InventoryReadEndpointsTest` and
  `InventoryResponseSelectionIntegrationTest`.
- Tests to add: two movements on the same lot in one transaction, and a second
  movement when the first emptied the oldest lot.
- Docs: `movements.md` (the first-deduction sentence goes), `models.md` (the
  lot's columns), `reading.md` (the value), `reversals.md` (the breakdown
  copied).
