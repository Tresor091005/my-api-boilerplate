# Proportional Split Specification

Goal: one rule to take a share of amounts held for a quantity, so that what is
taken piece by piece always adds up, part by part, to what was held, without a
minor unit lost or invented.

Date: 2026-12-23. Status: built as `Lahatre\Shared\Support\ProportionalSplit`,
used by nothing yet: what it replaces (section 5) changes with the specs that
rest on it. The first is the
[cost breakdown](../../../inventory/docs/specs/cost-breakdown.md) of inventory
lots, then the
[bundle stock tracking](../../../catalog/docs/specs/bundle-stock-tracking.md).

## 1. The rule

Some amounts are held for a quantity: the parts of a lot's cost for its 10
units, the amount and taxes of a sale line for its 12 kg. They are taken in
pieces: 3 units, then 4, then 3.

A piece of each part is **what should be taken once the piece is out, less what
should have been taken before it**, both counted from the part's total:

```
taken after k = floor(total × k / held)
piece        = taken after (before + taking) − taken after (before)
```

- Every part follows that rule on its own. Nothing is moved from one part to
  another, and nothing comes from outside: the same inputs always give the
  same piece, which can be computed again at any time to check it.
- Once the whole quantity is taken, `taken after (held) = total`: every part
  has been taken exactly once, whatever the pieces were.
- The cost of a piece is the sum of its parts.

## 2. The contract

A pure function in `shared`, with no database and no module of its own, so
that any module can use it: `piece()` for one amount, `pieces()` for parts.

- **In**: the totals of the parts, in minor units; the quantity they are held
  for; the quantity already taken; the quantity taken now. Quantities are whole
  numbers in the base unit.
- **Out**: the piece of each part.
- **Parts** are a list, each with its own identity (family, code, reference)
  that the function carries untouched. A part has either an `amount` or `parts`
  of its own, such as the components of a bundle; the rule then applies to each
  leaf.
- **What was already taken never goes down.** If it does, a later piece overlaps
  an earlier one: with 17 held for 3, returning 1 (5) then 2 (12), cancelling
  the first and returning 1 again gives 6, and 18 came back for 17. Where a
  piece may be given back, split what is left instead: the amount left, held for
  the quantity left, with nothing taken. Here 5 held for 1, so 5.
- Refused: a quantity taken now of zero or less, or one that, added to what was
  already taken, exceeds what is held.
- Amounts may be negative (a discount, later): the rule floors toward minus
  infinity, never toward zero, so the guarantee holds for them too.
- Products such as 10¹² minor units × 10¹⁵ milligrams exceed 64-bit integers:
  the computation uses `bcmath`, as the inventory already does.

## 3. Example

A lot of 10 yoghurts, held as base 1003, transport 57 and non-recoverable tax
143 (1203 in all). Three exits: a sale of 3, a transfer of 4, a sale of 3.

| Taken after | base (1003) | transport (57) | tax (143) |
| --- | --- | --- | --- |
| 3 | 300 | 17 | 42 |
| 7 | 702 | 39 | 100 |
| 10 | 1003 | 57 | 143 |

| Exit | base | transport | tax | Cost |
| --- | --- | --- | --- | --- |
| Sale of 3 (0 → 3) | 300 | 17 | 42 | 359 |
| Transfer of 4 (3 → 7) | 402 | 22 | 58 | 482 |
| Sale of 3 (7 → 10) | 301 | 18 | 43 | 362 |
| **Total** | **1003** | **57** | **143** | **1203** |

A return of 1 yoghurt out of the first sale, then of the 2 others, applies the
same rule to that exit's piece, held for 3:

| Return | base (300) | transport (17) | tax (42) | Cost |
| --- | --- | --- | --- | --- |
| 1 (0 → 1) | 100 | 5 | 14 | 119 |
| 2 (1 → 3) | 200 | 12 | 28 | 240 |
| **Total** | **300** | **17** | **42** | **359** |

## 4. Where it is used

- **Stock exits** (inventory): a sale, a transfer, a component taken by an
  assembly. The lot holds the totals, its `quantity − on_hand` is what was
  already taken, and the exit records its piece on its movement.
- **Undoing part of an exit**: a customer return of part of a delivery, later a
  return to the supplier. The exit's recorded piece is what is held; the return
  document knows what already came back. A return can be cancelled, so it splits
  what is left of the piece. Undoing a whole exit copies its piece and needs no
  computation.
- **Taking a bundle apart** (catalog): the bundle lot holds its components'
  parts, nested.
- **Partial invoicing** (later): a `progress_billing` sale invoices each
  delivery its piece of the line's amount and taxes; a credit note for a
  partial return takes its piece of what was invoiced. Goods that came back are
  delivered and invoiced again, so each invoice splits what is left to invoice;
  invoices less credit notes then add up exactly to the line.

## 5. What it replaces

Two splits are written by hand today, each its own way:

- `InventoryService`: an exit costs its lot's `unit_cost` per unit, and the
  first exit of the lot also carries the whole `cost_remainder`.
- `BundleStockOperationService`: taking apart splits the bundle's cost by base
  quantity, wrong across units (500 g of flour weighs 500 000 against 1 sachet).

Both give way to this rule. What it changes in inventory (the cost of an exit,
the lot's columns, the value of the stock) is in the
[cost breakdown](../../../inventory/docs/specs/cost-breakdown.md) spec.

## 6. Tests the function needs

- Every part adds up to its total once the quantity is taken, over every way of
  cutting 1 to 12 units into pieces.
- A part smaller than the quantity (2 minor units over 10 units): pieces of 0
  and 1, adding up to 2.
- A part of 0, a negative part, a single unit, a single part.
- Nested parts: each leaf adds up to its total.
- Large totals and quantities, beyond 64-bit products.
- A piece given back: splitting what is left still adds up to the total.
- Refusals: a piece of zero or less, a piece beyond what is left.
- The same inputs give the same piece.
