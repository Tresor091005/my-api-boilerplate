# Bundle Stock Tracking Specification

Goal: let a bundle mix tracked and untracked components, and give each
component its own cost back when a bundle is taken apart.

Date: 2026-12-23. Status: work in progress, nothing is built.

Section 1 is agreed. Sections 2 and 3 are a proposal waiting for a yes.
Section 4 is what comes next, outside this spec.

## 1. Agreed

- An assembled bundle is a product of its own and leaves as one. No "kit" whose
  components leave the stock at the sale: it would split what is meant to be one.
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

## 2. A component whose tracking changed since the assembly

**Quantities follow today's setting, the cost follows what happened at the
assembly.**

Example: 2 yoghurts (tracked, 100 each) and 1 ribbon (untracked) make a bundle
worth 200. Then the yoghurt stops being tracked and the ribbon starts.

- Selling the bundle: nothing changes, it leaves at 200.
- Taking it apart:
  - the yoghurts come back uncounted, and their 200 leave the stock with them;
  - the ribbon comes in, 1 unit at cost 0, since its cost was never known. Its
    margin will look too good; that is preferred to an invented cost.
- When no component is tracked any more, taking apart is still allowed: the
  bundle goes out and nothing comes in. A refusal would leave it stuck.

## 3. The cost noted on the lot

At the assembly, the lot of the bundle records what each component cost.

- It is kept in the `metadata` of the lot, which already follows a transfer and
  a cancelled delivery. No new table.
- **The note is protected.** `PATCH /v1/inventory/stocks/{stock}` replaces the
  whole `metadata`, so the note goes under a reserved key that this endpoint can
  neither change nor remove.
- Each assembly creates its own lot, with its own note. Taking apart several
  lots adds up what each one gives. Example: 5 bundles with yoghurts at 100
  (1000 in all), then 5 at 120 (1200). Taking 7 apart, oldest first, gives back
  14 yoghurts for 1000 + 480 = 1480.
- **A lot without a note** (bundles found by a future count): the cost is split
  by quantity as today, between the tracked components only.
- This also fixes the current split by base quantity, which is wrong across
  units: with 500 g of flour and 1 sachet it weighs 500 000 (mg) against 1, so
  the flour takes nearly all the cost. It answers Q13 of the
  [author questions](../../../../docs/decisions/documentation-author-questions.md).

Code to change:

- `BundleStockOperationService`: `assertOperationState`,
  `validateOperationFields` (skip untracked components), both transactions,
  `detachIncomingMovements`. Inventory already drops the movements of an
  untracked item, so the cost must be split before that, or a share is lost.
- `BundleService::inventoryWithStockTracking`: the default.
- `ManageInventoryStockService::updateMetadata`: the reserved key.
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
- Proposed order: finish the bundles, then stock entry and correction, without
  which a real seller cannot use stock tracking.
