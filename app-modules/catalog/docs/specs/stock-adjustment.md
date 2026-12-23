# Stock adjustment

A stock adjustment corrects the quantities the system holds when they no longer
match the shelves. Agreed on 2026-12-23.

## One gesture

An adjustment is a document that applies as soon as it is created. It has no
draft, cannot be edited, deleted or cancelled: a mistake is corrected by another
adjustment, and both stay in the history with their author and reason.

- It covers several items and several stock locations at once. It is all or
  nothing: one refused line refuses the whole adjustment.
- An item appears once per location.
- The reason is a free text, required.

It is meant for small corrections ("Jean took 4 for personal use"). Loss will get
its own flow, as purchase will, and until then an adjustment records it. The
physical count, a longer work, will end by creating one adjustment. Both are in
the [roadmap](../../../../docs/roadmap.md#stock-location).

## Two ways to say it

The mode is chosen for the whole adjustment, never line by line.

| Mode | The user says | 10 on hand, the line says | Result |
|---|---|---|---|
| `absolute` | how many there are | 12 | 2 enter |
| `relative` | how many more or fewer | -3 | 3 leave, 7 remain |

An absolute line also sends `expected_quantity`, the quantity the screen showed.
When the stock is no longer that one, the line is refused and the goods are
counted again. Without it, a sale made during the count would be undone: 10
shown, 9 counted, 1 sold meanwhile, and setting 9 would bring back the unit just
sold. A relative line needs no such check: "3 fewer" stays true whatever was sold.

Two adjustments of the same location wait for each other, so two people counting
12 at once do not add the gap twice: the second finds the stock changed.

Goods on hand include the blocked ones, which are on the shelves too.

## What moves

| The line | Effect |
|---|---|
| lowers the quantity | The gap leaves in the usual order of the lots, or from the lots the user names (`stock_ids`), at its exact cost |
| raises the quantity | The gap enters as a new lot, at the average cost of the goods on hand |
| raises it when nothing is on hand | There is no average: the user gives the cost of the goods (`total_cost`, 0 when unknown) |
| changes nothing | Nothing moves; the line stays as a proof that the count was right |

- The quantity may go down to zero, never below.
- It may not go below what is blocked: the refusal names who holds the goods, and
  they release them first.
- The cost of a gap is in the functional currency of the organization. Given when
  the goods on hand already have an average, it is refused rather than ignored.
- An item that expires needs the expiration date of the goods that enter, or the
  word that it is unknown, as for any entry.

## What is refused

An inactive item or location, an item whose stock is not tracked, a service, and a
unit of another group, as for a transfer. Adjusting bundles needs the
`catalog.bundle_assembly` feature, as transferring them does. All the lines
refused by these checks are answered together.

Inactive means no more activity, without exception for a correction: the item or
location is made active again to adjust what remains. Only goods blocked before
still leave an inactive location, or are released there, by whoever blocked them.

## What stays

Each line keeps the quantity before, the quantity after and the cost of the gap,
negative when goods left. The adjustment points to its one inventory transaction,
which tells the lots; it has none when no line changed anything.
