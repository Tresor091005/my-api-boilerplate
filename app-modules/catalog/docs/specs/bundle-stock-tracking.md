# Bundle Stock Tracking Specification

Goal: let a bundle mix tracked and untracked components, and give each
component its own cost back when a bundle is taken apart.

Date: 2026-12-23. Status: agreed, nothing is built. It rests on the
[proportional split](../../../shared/docs/specs/proportional-split.md) and the
[cost breakdown](../../../inventory/docs/specs/cost-breakdown.md) of inventory
lots, which come first. Section 4 comes after the sale's stock work, outside
this spec.

## 1. Agreed

- An assembled bundle is a product of its own and leaves as one. No "kit" whose
  components leave the stock at the sale: it would split what is meant to be one.
- A bundle is assembled only with at least one tracked component. Whether the
  bundle itself is tracked works as for a simple product: a tracked one needs a
  location and stock to enter or leave, an untracked one ignores both.
- So a bundle with stock is tracked and came from at least one assembly. As
  for any item, inventory lets its tracking be turned off only once its stock
  is 0 (`item_has_active_stock`); a component that stopped being tracked went
  through 0 too.
- The bundle keeps its own tracking setting, the same one as any item. It
  answers one question: does the seller count their bundles?
  - Always tracked would make some bundles unsellable: on a plan without
    `catalog.bundle_assembly`, or when no component is tracked.
  - Never tracked would make assembly useless.
- **Nothing is refused when composing a bundle.** An untracked bundle may hold
  tracked components: its sales move nothing, so the stock of the components
  stays too high until a count corrects it (section 4).
- **Assembly accepts a mix** and moves only the tracked components. Today it
  refuses any untracked one (`component_tracking_disabled`).

| Components | Tracked bundle | Untracked bundle |
| --- | --- | --- |
| All tracked | works today | allowed, nothing moves |
| Mix | to build: tracked ones go out, the bundle comes in, the others are ignored | allowed, nothing moves |
| None tracked | assembly refused: the bundle would come in without any cost | normal, nothing is counted |

- The cost of the bundle is that of its tracked components only.
- **Default tracking.** Left unsaid, a bundle is tracked when the plan has
  assembly **and** at least one component is tracked. Today only the plan
  counts, so a bundle without tracked components is born tracked and cannot be
  sold until its tracking is turned off.

## 2. Taking apart, when a component's tracking changed since the assembly

**Quantities follow today's setting, the cost follows what happened at the
assembly.** Only a tracked bundle with stock is ever taken apart.

Example: 2 yoghurts (tracked, 100 each) and 1 ribbon (untracked) make a bundle
worth 200. Then the yoghurt stops being tracked and the ribbon starts.

- Selling the bundle: nothing changes, it leaves at 200.
- Taking it apart:
  - the yoghurts come back uncounted, and their 200 leave the stock with them;
  - the ribbon comes in, 1 unit at its average cost in the location it lands
    in, since its cost was never noted; at 0 when it has no stock there, 0 then
    being that average. Its margin may look too good; that is preferred to an
    invented cost.
- When no component is tracked any more, taking apart is still allowed: the
  bundle goes out and nothing comes in. A refusal would leave it stuck.

## 3. The cost of each component, kept on the bundle's lot

Each assembly creates its own lot of the bundle, as any entry does. Its
[cost breakdown](../../../inventory/docs/specs/cost-breakdown.md) is the list of
its tracked components, each with its quantity in one bundle and the parts its
exit took:

- an assembly of 5 bundles of 2 yoghurts and 1 sachet of sugar takes 10
  yoghurts and 5 sachets out of their lots. Their exits record their pieces,
  say yoghurts base 803, charge `transport` 46, non-recoverable tax 115, and
  sugar base 52;
- the bundle's lot holds those pieces as they are, as its totals: component
  yoghurt, 2 per bundle (base 803, transport 46, non-recoverable tax 115),
  component sugar, 1 per bundle (base 52). Its cost is 1016, its `unit_cost`
  203. A component taken from several lots adds up their pieces, part by part.
- Seen by family, the lot reads base 855, transport 46, non-recoverable tax 115,
  the sum of its components.

**Selling or transferring bundles** is an exit like any other: the split rule
takes its piece of every part of every component, and the lot's
`on_hand_cost` goes down by it. Nothing else changes.

**Taking bundles apart** is an exit of the bundle's lot too. Its piece holds,
for each component, the parts the taken bundles carry; each tracked component
comes in, in the chosen location, as a new lot whose breakdown is its piece.
Taking 2 bundles apart after 1 was sold (unit 1 → 3 of 5):

| Component part | Lot total | Taken after 1 | Taken after 3 | Comes back |
| --- | --- | --- | --- | --- |
| yoghurt base | 803 | 160 | 481 | 321 |
| yoghurt transport | 46 | 9 | 27 | 18 |
| yoghurt non-rec. tax | 115 | 23 | 69 | 46 |
| sugar base | 52 | 10 | 31 | 21 |

4 yoghurts come back at 385 and 2 sachets at 21: 406, exactly what the 2
bundles leave at. Taking several lots apart adds up what each gives, component
by component.

With section 2:

- a component still tracked comes back with its piece;
- a component no longer tracked does not come back, and its piece leaves the
  stock with the bundle;
- a component tracked since has no piece: it comes in as a single `base` part
  at its average cost in the landing location, 0 when it has no stock there.

**An average cost is applied to the whole quantity, then rounded once**:
quantity × `SUM(on_hand_cost)` / `SUM(on_hand)`. Rounded per unit first, 500 g of
flour worth 500 would be worth 0, since a milligram costs 0.001.

**A bundle's lot without a component breakdown** (bundles found by a future
count, a single `base` part): the exit's cost is split between the tracked
components by what each is worth today, its quantity times its average cost in
the landing location, with the same split rule (the weights stand for the
quantities). Three bundles found at 600, taken apart into 6 yoghurts at an
average of 110 and 3 sachets at 12: weights 660 and 36 (696 in all), so the
yoghurts come in at 600 × 660 / 696, rounded down, 568, and the sugar at the
rest, 32. A component with no stock there weighs 0 and comes in at 0. When none
has any, every weight is 0 and the cost is split equally between them.

Never by base quantity, which is wrong across units: with 500 g of flour and 1
sachet it weighs 500 000 (mg) against 1, so the flour takes nearly all the
cost. It answers Q13 of the
[author questions](../../../../docs/decisions/documentation-author-questions.md).

Code to change:

- `BundleStockOperationService`: `assertOperationState` and
  `validateOperationFields` (a mix of tracked and untracked components, at least
  one tracked); the assembly writes the components' pieces as the lot's
  breakdown; taking apart enters each tracked component with its piece
  (`detachIncomingMovements`), instead of the split by base quantity.
- `BundleService::inventoryWithStockTracking`: the default tracking.
- Tests: `BundleStockOperationServiceTest`, where "detaches bundle stock and
  allocates its cost by component quantity" pins the current split.
- Docs: `docs/modules/billing.md`, on the default tracking.

## 4. Next, outside this spec

**Stock can be neither entered nor corrected through the API today.** The
inventory engine knows the `in` and `adjustment` transactions, but no endpoint
calls them: the only stock comes from the demo seeder. A seller can transfer,
assemble, sell, and change the date or the metadata of a lot.

- An upward adjustment also needs stock already there, to take its average
  cost, so it cannot create a first stock.
- The count and the losses are in the [roadmap](../../../../docs/roadmap.md),
  under stock outside sales.
- Order agreed on 2026-12-23: finish the bundles, then stock correction and
  entry, after the sale's stock work; an entry weighs as much as a sale.
