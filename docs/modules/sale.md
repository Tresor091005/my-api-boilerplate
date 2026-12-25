# Sale module

A sale records what a customer buys, at which prices and under which
conditions. It is the pivot of the engine drawn in `dossier-A3.pdf`: delivery,
invoices and payments all start from it. This first slice builds the sale up
to its confirmation; a confirmed sale creates no invoice and takes no stock
out yet. The data model is drawn in `sale.pdf` and `Sale-boilerplate.png`.

The module lives in `app-modules/sale` and depends on shared, master,
organization, catalog, customer and tax. Routes are listed in
[the endpoint reference](../api/endpoints.md#sale).

## Gestures and actors

- A sale moves by four gestures: sell (prepare, validate, confirm), invoice,
  collect (receive money and allocate it to an invoice) and deliver (take the
  goods out of stock). The invoice is never a gesture of its own: it is born
  with another one. Only selling exists in this slice.
- Actors are roles. Each gesture has its permission, and nothing is written
  for a seller, a cashier or a storekeeper. One person holding every
  permission sends the gestures in a single action.
- What passes from one actor to the next is an approved sale. It is locked, so
  nobody receives different information.
- In the modes that invoice at confirmation (`counter`, `bill_and_hold`)
  the invoice is born at confirmation. To leave no invoice behind a customer
  who never pays, the one who collects is the one who confirms.

## Sale conditions

A sale runs in one of three fixed modes, `SaleMode`. The mode says when the
invoice is born and when the goods leave. Nobody creates or edits a mode, and
a sale never sets its invoicing or delivery itself: both follow from its mode,
and a payload that sends them is ignored.

| Mode | Invoicing | Delivery |
| --- | --- | --- |
| `counter` | `invoice_on_confirmation` | `immediate` |
| `bill_and_hold` | `invoice_on_confirmation` | `deferred` |
| `progress_billing` | `invoice_on_fulfillment` | `deferred` |

- **Invoicing.** `invoice_on_confirmation`: one invoice for the whole sale,
  born at confirmation. `invoice_on_fulfillment`: one invoice per delivery,
  born when the delivery is prepared, before the goods leave.
- **Delivery.** Immediate: everything leaves at confirmation. Deferred: one or
  several deliveries later.
- **The mode of a sale** is the one typed on the draft. When none is typed, it
  is the default mode of the organization, read at each write of the draft: a
  replacement that leaves `mode` out takes the default again. Changing the
  default never touches a sale already written, since each sale keeps its own
  mode. Confirmation keeps it too.
- **The default mode of the organization** is its only sale setting
  (`sale_settings`, `GET` and `PUT /v1/sale/settings`). An organization that
  never wrote it sells in `counter`.
- **Required payment share**, from 0 to 100 %, typed on the sale. It is 100 %
  unless the sale lowers it: when `required_payment_percent` is left out or
  sent empty, 100 applies. The goods of a delivery leave only when that share
  of its invoice is paid: the invoice of the sale in the modes that invoice at
  confirmation, the invoice of that delivery alone in `progress_billing`.
- **Credit.** Any share below 100 is a credit, whether it is a deposit or 0.
  A credit:
  - needs an approval, for the reason `credit_granted` (see
    [Approval](#approval));
  - goes only to a named customer. The walk-in customer, also when it is
    chosen by leaving `customer_id` out, never gets a credit: the draft is
    refused as soon as it is written, and again at validation if it ever
    reached the sale some other way;
  - needs a payment due date.
- **Payment due dates** are dates, never delays in days, and two are
  independent of each other:
  - the date typed on the sale (`payment_due_date`), kept as sent;
  - the date of the customer (`customer_customers.payment_due_date`), which is
    only used when the sale has none.

  A date from today on is a date that counts; a past date does not. "Today" is
  the current day in the timezone of the organization
  (`OrganizationInterface::today()`). A date typed on a sale must be from
  today on when it is written.

  The date that applies is never stored. It is read when needed: the date
  typed on the sale, else the customer's current date, and only for a credit.
  A sale paid at once has none. The customer's date is never copied onto the
  sale: a credit sale without a date of its own follows it, so when the
  customer's date is moved, those sales move with it. At validation, the credit is refused if the
  typed date has passed since the draft was written, or if no date applies (the customer's
  is empty or past). The way out is to type a date on the draft, to set one on
  the customer, or to require 100 %.

Confirmation also refuses a credit whose date that applies has passed since
validation; for an approved sale the way out is to reopen it, type a date from
today on and validate again.

The customer's date can be moved freely but cannot be emptied while credit
sales follow it: those in `waiting_approval`, `approved`, `active` or
`cancelling` with no `payment_due_date` of their own and a share below 100 %.
The customer module asks the sale module through
`CustomerUsageInterface`, without depending on it. The way out is to
keep a date on the customer and move it, since confirmed sales cannot be changed.

A customer with sales under way (the same four statuses) cannot be deleted,
through the same contract. The way out is to finish or abandon those sales,
or to deactivate the customer instead.

An inactive customer takes no new commitment, and what is confirmed goes on.
Writing a draft, validating, approving and confirming refuse an inactive
customer, and validating and approving also refuse one deleted since the draft.
A customer can be deactivated at any time, with sales under way: a sale waiting
for approval or approved is refused at its next gesture, and can still be
rejected, reopened or abandoned. An `active` or `cancelling` sale goes on
(cancelling and resuming, then delivery, invoicing and payment in later
slices).

Not covered: refusing an order until its deposit is paid. The payment is
checked when goods leave, not at confirmation. Until then, the one who
collects the deposit is the one who confirms.

## Statuses

| Status | Meaning |
| --- | --- |
| `draft` | Freely editable. |
| `waiting_approval` | Locked, waiting for someone allowed to approve. |
| `rejected` | Refused with a reason; reopened to be corrected, or abandoned. |
| `approved` | Locked, authorized and ready to be confirmed. |
| `active` | Confirmed and being served. |
| `completed` | Nothing remains to do. |
| `cancelling` | Total cancellation under way: what was done is being undone. |
| `cancelled` | A confirmed sale entirely undone. |
| `abandoned` | Dropped before confirmation. |

- The number is given at creation (`BusinessNumberService`, key `sale`,
  `S-{YEAR}-{SEQ}` with a six-digit sequence, such as `S-2026-000001`, reset
  yearly). A sale dropped before confirmation is abandoned, never deleted, so
  the sequence has no gap. `cancelled` is reached only from a confirmed sale.
- `cancel` puts an active or completed sale in `cancelling`. `resume` takes
  it back to `active` while the cancellation is not finished; whatever was
  already undone stays undone, since a partial correction does not cancel a
  sale. Only the system makes it `cancelled`, once what was invoiced, delivered and paid
  is given back, and sets `cancelled_at`.
- Only the system sets `completed`: everything sold is delivered, invoiced and
  paid. Neither `completed` nor `cancelled` is reached in this slice: the
  system part comes with invoices, deliveries and payments. A return or a credit note will bring the sale back to
  `active` until the exchange or the refund is done; it is then `completed`
  again by itself.
- Paid and delivered are not statuses. Two indicators on the sale will say
  where payment and delivery stand, and the work lists (to collect, to
  deliver) will filter on them.

The statuses run on the [shared state machine](shared.md#state-machine); the
sale is the first module to use it. `SaleStatus` and `SaleEvent` are enums of
this module and the frozen graph is bound in `SaleServiceProvider` as the
singleton `sale.state.machine`, given to `SaleWorkflowService`. A guard
receives a `SaleTransitionContext`: whether the sale needs an approval, and
whether the one acting may approve. Each gesture locks the sale row, moves it
and writes its transition in one transaction. Before checking anything, a
gesture the status never allows is refused, so the answer does not depend on
the data.

| Event | From | To |
| --- | --- | --- |
| `validate` | `draft` | `approved` when nothing needs approval or the one validating may approve; otherwise `waiting_approval` |
| `approve` | `waiting_approval` | `approved` |
| `reject` | `waiting_approval` | `rejected` |
| `reopen` | `waiting_approval`, `rejected`, `approved` | `draft`; the approval and its reasons are lost |
| `confirm` | `approved` | `active` |
| `abandon` | `draft`, `waiting_approval`, `rejected`, `approved` | `abandoned` |
| `cancel` | `active`, `completed` | `cancelling` |
| `resume` | `cancelling` | `active` |
| `change_sources` | `waiting_approval`, `approved`, `active` | the same status |

Two events of `SaleEvent` are kept in the transitions but are not part of the
graph: `create`, the first transition of a sale, and `change_mode`, written by the
system when a return turns a `counter` sale into a `bill_and_hold` one (see
[Returns](#returns)).

## Approval

Every sale goes through `approved`, even with nothing to approve. Whoever
holds the `approve` permission approves by acting; the others wait for someone
who holds it.

- What needs approval today: a credit, any required payment share below
  100 %, and nothing else. The reason is `credit_granted`. It is kept on the
  sale (`approval_reasons`, a list) and settled at validation. A sale paid
  at once has no reason, and one that goes back to `draft` loses them. A
  credit needs the approval even when the date typed is far away.
- Later reasons join the same list: the customer's maximum debt, the maximum
  credit on one sale, overdue invoices, a special price, a quantity.
- Validating and confirming are two separate actions: the seller validates,
  the cashier confirms, and `confirm` is refused on a draft. One person
  holding every permission sends the two in a row, and a front end may chain
  them if it wants.
- Every gesture that commits the sale checks it again against today: the one
  who validates sends the version of the draft they read, and validating,
  approving and confirming each calculate the sale again with today's
  customer, catalog, taxes and stock. A line no longer sellable, a tax that
  changes an amount or a stock that no longer covers the sources refuses; the
  way out is to reopen, read again and validate.
- Until the approval, a catalog price that moved refuses
  (`prices_changed_since_draft`): the sale takes the new price. The approval
  covers the prices: a price that moves after it does not change the sale on
  its own, and confirmation asks the cashier instead (see below); keeping the
  approved price grants a price, so it needs its own permission.

### What confirmation does

Confirmation first checks that the due date that applies, for a credit, has
not passed. It then calculates the sale again with today's catalog and taxes,
at the approved unit prices, and refuses if the customer may no longer buy or
a line is no longer sellable at its level (see the refusals below). A price
removed from the line's level counts as no longer sellable. The mode, the
share and the due dates stay as they were.

It then looks for catalog prices that moved since the approval: a line whose
level now holds another price, or whose item is now priced at a level the
customer was tied to since. Unless the call sends `keep_approved_prices: true`,
it refuses, naming each line with its approved price and the current one (and
the customer's level when that is where the price comes from); the context
lists them as `price_changes`. The cashier then either confirms again with
`keep_approved_prices: true`, and the sale is sold at the approved prices, or
reopens the sale to take the new ones, which needs a new approval. The flag
covers prices only.

Last, it compares, for each line, what the customer pays: the unit price, the
five amounts and the amount of each tax. A renamed item, tax or level, or a
changed tax bracket the line does not reach, does not count. A tax that changes
an amount refuses, even with `keep_approved_prices`. It names the lines that
differ by their SKU and unit code. If nothing differs, the sale stays as it was
approved, copies included: it only sets `confirmed_at` and becomes `active`.
The version does not grow. It creates no invoice. The stock follows the mode
(see [Fulfillment](#fulfillment)): a `counter` sale is handed over at once
from its sources, a `bill_and_hold` sale blocks them, a `progress_billing`
sale moves nothing. A stock that moved since validation refuses the
confirmation, and nothing moves.

## Fulfillment

The full design is in [the fulfillment spec](../../app-modules/sale/docs/specs/fulfillment.md).
Each mode is one `FulfillmentFlow` (`SaleMode::flow()`); the services ask it
what moves instead of testing the mode.

- **Which lines move stock**: those whose item tracked its stock when the sale was
  confirmed (`is_stock_tracked` on the line) and still does. A line sold without stock
  goes on so to its end, deliveries and returns included, even if its item is
  tracked since: only new sales are. The other way round, an item stops being
  tracked only when none is left, blocked goods included, so no sale holds any; its
  lines then move no stock. Every service asks `SaleSourceService::stockItems`. In
  `counter` and `bill_and_hold`, an item that changed between the approval and the
  confirmation refuses the confirmation until the sources of its line follow.
- **Sources** (`sale_line_sources`): where a line's goods leave from, one row
  per line and warehouse, with an optional ordered list of lots
  (`stock_ids`). In `counter` and `bill_and_hold` the seller writes them with
  the draft, and every line whose item tracks stock must be wholly sourced at
  validation, which previews the `out` or `block` and names every shortage by
  line and warehouse (`sale.stock_short`). In `progress_billing` they are
  never written by the seller: completed fulfillments create and raise them,
  so they record where the goods left from. `delivered_quantity` counts what
  each source handed over. When goods are set aside again in another lot, after a
  cancelled fulfillment or a loss, that lot joins the ones the source names.
- **Preferred sources** (`sale_line_preferred_sources`), `progress_billing`
  only: the seller's wish, optional, partial, binding nothing.
- **Changing sources** (`PUT sales/{sale}/sources`, `change_sources`) while
  waiting for approval or approved, same checks as validation, keeping the
  approval; on an active `bill_and_hold` sale too, keeping what each source
  delivered or a ready fulfillment holds there; the free part the sale blocks
  is released and the new free parts blocked at once. Refused in
  `progress_billing`.
- **Fulfillments** (`sale_fulfillments`, `FL-{YEAR}-{SEQ}`): `draft` (nothing
  moves), `ready` (picked: a `progress_billing` fulfillment blocks its goods
  under its own reference; a `bill_and_hold` one moves nothing, the sale
  already blocks them, but the lots it names are left to it by every other gesture
  of the sale, and it is refused on lots the sale does not hold or another ready
  one counts on), `completed` (an `out` taking the blocked goods; each
  line keeps its `total_cost`), `cancelled` (a completed fulfillment recorded
  by mistake, erased with a reason: its `out` is reversed, so the goods come
  back at their cost, in a new lot of the same warehouse, blocked again for a
  `bill_and_hold` sale and free for a `progress_billing` one; lines and
  sources stop counting them, a `progress_billing` source left with nothing
  goes; it is final, a new fulfillment redoes it). A fulfillment never takes more than is left to
  deliver once the other ready fulfillments are counted, per line and, in
  `bill_and_hold`, per source. A line renders `delivered_quantity` and
  `left_to_deliver`; the sale keeps `is_fully_delivered`, set when a
  fulfillment completes the last of its lines, and lists filter on it. A `counter` sale takes no fulfillment: confirmation
  records one, completed, until a return changes its mode.
- **Losses on the way** are declared when completing: goods that left the
  stock and never reached the customer (`lost_quantity`, `lost_cost` on the
  fulfillment line, `loss_reason` on the fulfillment). They come from the lot
  the loss names (`stock_id`), when it is known, or else from the last units the
  line took, at the exact cost of each lot, kept in
  `sale_fulfillment_line_losses`. No more stock moves;
  the sale owes them again (`delivered_quantity` and the source's delivered
  part count only what arrived). A `bill_and_hold` sale holds again in the
  same warehouse what is there (`held_again_quantity`); what is not leaves the
  source, for `change_sources` to cover. A `progress_billing` source keeps its
  quantity, since the goods did leave from there. What the customer finds
  wrong after the handover is a return, not a loss. Cancelling such a
  fulfillment undoes it all: every good comes back, the sources get back only
  what their line still lacks, and the sale releases what it holds beyond
  what its sources still owe.
- **Cancel** is refused once goods moved: blocked by the sale, or taken or
  blocked by a ready or completed fulfillment, even when they all came back.

## Returns

The full design is in [the return spec](../../app-modules/sale/docs/specs/return.md).
Every mode takes returns. A `counter` sale has no way to owe goods again, so the
completion of its first return turns it into a `bill_and_hold` one, for good, even
if that return is cancelled; its transitions keep a `change_mode`. Its goods were
never blocked, so cancelling the fulfillment of its confirmation afterwards blocks
them for the sale.

A return (`sale_returns`, `RT-{YEAR}-{SEQ}`) records goods that come back after a
delivery done right. What comes back is owed again, and a new fulfillment serves
it.

- **Lines** (`sale_return_lines`): the sale line, the warehouse the goods come
  back to, the quantity, and, when someone knows them, the delivery
  (`fulfillment_id`) and the lot (`stock_id`, with its delivery) they came from.
- **Statuses**: `draft` (moves and holds nothing, changed or deleted freely),
  `completed`, `cancelled`. Quantities are checked when a draft is written and
  again at completion.
- **Which goods**: lines that name a lot are served first, then those that name a
  delivery, then the others from the latest delivery, its last lot first. What was
  lost on the way or already came back is left out (`DeliveredGoods`).
- **Completing** brings the goods in, each origin as a lot of its own: the exact
  cost it left at, and the date its former lot has now. What each line took
  back, delivery by delivery and lot by lot, is kept in
  `sale_return_line_origins` and rendered with `include=lines.origins`. Line and
  source stop counting the goods as delivered (`DeliveryCounterService`).
- **In `bill_and_hold`** the goods that come back are blocked for the sale at once
  (`HeldReturnService`): the source of the warehouse they come back to grows, or is
  created, by what the source they left from loses, and gets the new lots when it
  names its lots. In `progress_billing` they come back free.
- **A line that moves no stock** (see [Fulfillment](#fulfillment)) comes back
  without a warehouse: only the counters of the sale follow.
- **Cancelling** a return recorded by mistake, with a reason, takes the goods out
  again and counts them as delivered; it is final. A `bill_and_hold` sale frees the
  lots that came back, then, if the seller moved them since, what its sources hold
  beyond what it still owes: in the warehouse of the return first, then where the
  line holds the most, never what a ready fulfillment holds.

## What a sale holds

Amounts are stored in minor units of the currency (`bigint`) and rendered as
decimal strings, like prices.

### `sale_settings`

| Column | Meaning |
| --- | --- |
| `organization_id` | Unique: one row per organization at most. |
| `default_mode` | One of the three modes. |

The row is created by the first `PUT /v1/sale/settings`, in one statement, so
two first writes at the same moment cannot both insert. Without a row the
default mode is `counter`. The row is never deleted.

### `sale_sales`

| Column | Meaning |
| --- | --- |
| `number` | Unique in the organization. |
| `status` | One of the nine statuses. |
| `version` | Starts at 1 and grows by one with each write of the draft. |
| `customer_id`, `customer_name` | The customer and the copy of its name. |
| `currency_code` | The currency of the sale: every line's price level is in it, today the functional currency. |
| `mode` | One of the three modes. There is no `invoicing` or `delivery` column: both are derived from the mode when the sale is rendered. |
| `required_payment_percent` | 0 to 100, 100 unless the sale lowers it. |
| `payment_due_date` | The date typed on the sale, or empty. It is never filled from the customer; the date that applies is read when needed (`due_date` in the API). |
| `approval_reasons` | Why an approval is needed (a list, today only `credit_granted`), or empty; settled at validation and emptied when the sale goes back to `draft`. |
| `lines_base_total`, `lines_tax_total`, `lines_total`, `total` | Sums of the lines: before tax, taxes (included and added), to pay; `total` equals `lines_total` until charges exist. |
| `confirmed_at`, `cancelled_at` | When the sale was confirmed, and when the system made it `cancelled`. |

A sale is never deleted. The customer, and on each line the item and the
price level, are protected by composite foreign keys, so none of them leaves
the database while a sale holds it. A sale is read with its customer even when that
customer was deleted since.

### `sale_lines`

| Column | Meaning |
| --- | --- |
| `position` | The order in which lines were sent, from 1. |
| `catalog_item_id`, `quantity`, `display_unit_code` | The item, its quantity and the unit it is sold and priced in. Like bundle items and stock transfer lines, `quantity` is stored in the ratio-1 base unit of the item's unit group (3 `kg` is stored as 3 000 000, the base of mass being the milligram) and rendered in the unit sold in; a quantity is sent whole, from 1 to 1 000 000 000, in that unit. `display_unit_code` is rendered as `unit_code`. |
| `item_type`, `item_name`, `item_sku`, `unit_name`, `unit_amount` | Copies: what the line must still show when the catalog changes. The name of a variant is its product name followed by its option values, such as `Shirt (Red, L)`, in the order given to the variant. `unit_amount` is the price of one unit sold in, not of a base unit. |
| `price_level_id`, `price_level_name` | The price level the line is sold at, chosen by the seller, and the copy of its name. A sale may hold lines at several levels. |
| `tax_profile_id` | The tax profile used, empty for an item without one. |
| `amount` | `unit_amount` times the quantity in the unit sold in. |
| `base_amount`, `included_tax_amount`, `added_tax_amount`, `total_amount` | Before tax, taxes the price already contains, taxes added on top, to pay. |
| `tax_result` | The calculation kept as it was (`TaxResultViewData`, `schema_version` 2), in minor units, with the taxes the price contains. The API renders it with its amounts as decimals. |
| `is_stock_tracked` | Whether the item tracked its stock when the sale was confirmed; empty before. |

One line per item and unit. At most 250 per sale (`config/child-limits.php`).
The lines of a draft are replaced at each write and are never changed once the
sale is confirmed, except by the recalculation of the confirmation itself.
There is no VAT column and no discount. A line amount, and each of its
calculated amounts, may not exceed 18 digits, nor may a total exceed what a
`bigint` holds.

### `sale_transitions`

One row per gesture: the event (`create` included, from no status), the
status before and after, who acted (`created_by`, the member role, empty
outside a request such as a seeder), when, and the reason given (required when
rejecting, optional when abandoning or cancelling). A small history beside the
sale, until a global audit trail exists. The sale keeps `created_by`, the
member role that wrote the draft: only that member replaces it, under any of
their roles. A fulfillment keeps `created_by`, `ready_by` (the last one to make
it ready), `completed_by`, `cancelled_by` with its `cancellation_reason`, and
the `loss_reason` given at completion. A return keeps `created_by`,
`completed_by`, and `cancelled_by` with its `cancellation_reason`. Every inventory transaction of the sale names its
gesture in its `metadata`: `sale_transition_id` for confirmation and
`change_sources`, `sale_fulfillment_id` for a fulfillment, `sale_return_id` for a
return. It has no limit per
sale.

### On the customer

`customer_customers` gains `payment_due_date` (a date, or empty) and
`is_walk_in`. The walk-in customer serves counter sales: it is created the
first time the organization needs it, named "Walk-in customer" (an individual,
active), there is one per organization, and it cannot be deleted; it may be
renamed or deactivated, and an inactive one is refused like any customer.
`Lahatre\Customer\Contracts\CustomerInterface::walkInCustomer($organizationId)`
gives it to other modules, inside their transaction. It is safe when two
requests ask at the same moment.

The customer's `payment_due_date` is sent on create and update as `Y-m-d`, from
today on in the organization's timezone, or `null` to empty it; left out on an
update it stays as it is. The date is the one a credit sale falls back on
when it has none of its own (it is never copied, so moving it moves those
sales), and a past date stored on the customer no longer counts. It cannot be
emptied while credit sales follow it. `is_walk_in` is rendered and never accepted from a request. A
database index allows one walk-in customer per organization.

## Writing a draft

A draft is sent whole at each write: there is no call per line. Each write
recalculates every line and keeps the amounts.

```json
{
  "customer_id": "…",
  "mode": "bill_and_hold",
  "required_payment_percent": 30,
  "payment_due_date": "2026-12-31",
  "lines": [
    { "catalog_item_id": "…", "unit_code": "kg", "quantity": 3, "price_level_id": "…", "unit_amount": "1500" }
  ],
  "version": 4
}
```

- `customer_id` may be left out: the sale then goes to the walk-in customer.
  An inactive customer is refused.
- `mode` may be left out or sent empty: the default mode of the organization
  applies (`counter` when it set none). An unknown mode is refused by
  validation (422, on the field). `invoicing` and `delivery` cannot be sent.
- `required_payment_percent` is a whole number from 0 to 100. Left out or sent
  empty, it is 100. Below 100 it is a credit: it is refused for the walk-in
  customer (also when `customer_id` is left out), and it needs a due date
  later, at validation (see [Sale conditions](#sale-conditions)).
- `payment_due_date` is `Y-m-d`, today or later in the timezone of the
  organization; another format or an earlier day is refused by validation
  (422, on the field). It is kept as sent, also when the share is 100.
  Nothing is settled before validation.
- `lines` holds 1 to 250 lines, each item and unit once. An item must exist,
  be active, not be a service (services are not sold yet) and be sold in a
  unit of its unit group. A refusal names the item and the unit.
- Each line names its `price_level_id` and its `unit_amount`: the seller chooses
  the price, the system never does; it only checks what is sent. The level
  must be of the organization and not deleted (validation, on the field). When
  the customer has a price level of their own and the item has a price there
  for that unit, the line must be at that level; an item their level has no
  price for may be sold at any level. Every level must be in the functional
  currency, the only one taxes are calculated in, so a customer whose own
  level is in another currency cannot buy the items it prices. The item must
  have a price at the level for that unit; the way out is to set the price.
  `unit_amount` is the unit price read at that level, as the catalog keeps it
  (`catalog_item_prices.amount`, taxes it contains included, such as `"1500"`):
  if the price changed since it was read, the line is refused, so a sale is
  never written on a price the seller did not see. A seller cannot sell at
  another amount than the catalog's yet. It is the same name the line
  keeps and renders; the line's `amount` is that price times the quantity.
- `version` is required when replacing a draft and must be the one read.
  Only a `draft` is replaced; the replacement is made with the row locked.
- Ids that point nowhere in the organization (a deleted customer, a line item,
  unit code or price level) are refused by validation (422, on the field).

The catalog gives the sale what it sells through
`Lahatre\Catalog\Contracts\CatalogInterface::sellableItems($organizationId,
$requests)`: for a list of (item, unit, price level), the name, SKU, type,
activity, tax profile, unit, level name and currency, price and included taxes
of each, keyed by `{catalog_item_id}:{unit_code}:{price_level_id}`. The sale
asks for each line at its own level, and at the customer's level when they
have one. It only reads, leaves out an item that does not exist or is deleted,
and leaves the level and price empty for a level that does not exist; the
sale decides what to refuse. The number of queries is fixed. Taxes come from
`Lahatre\Tax\Contracts\TaxInterface::resolveMany()`, in one call for all
lines, in the functional currency. A write therefore costs the same number of
queries for 2 lines as for 250. A line's `quantity` is passed to the tax
calculation as it is.

## Calls

All under `/v1/sale`, for the current organization, all behind `auth.api`.
Answers go through [response selection](../api/response-selection.md). Like
other modules, a write answers `204` by default; with `?response=resource` it
returns the sale (`201` on creation, `200` otherwise), and `?include=` renders
its relations in that answer.

| Gesture | Call | Permission |
| --- | --- | --- |
| List | `GET sales` | `sale_sale.view` |
| Read | `GET sales/{sale}` | `sale_sale.view` |
| Create a draft | `POST sales` | `sale_sale.create` |
| Replace the draft | `PUT sales/{sale}` | `sale_sale.update` |
| Validate | `POST sales/{sale}/validate` | `sale_sale.update` |
| Reopen | `POST sales/{sale}/reopen` | `sale_sale.update` |
| Abandon | `POST sales/{sale}/abandon` | `sale_sale.update` |
| Approve | `POST sales/{sale}/approve` | `sale_sale.approve` |
| Reject | `POST sales/{sale}/reject` | `sale_sale.approve` |
| Confirm | `POST sales/{sale}/confirm` | `sale_sale.confirm` |
| Cancel | `POST sales/{sale}/cancel` | `sale_sale.cancel` |
| Resume | `POST sales/{sale}/resume` | `sale_sale.cancel` |
| Read the settings | `GET settings` | `sale_setting.view` |
| Set the default mode | `PUT settings` | `sale_setting.update` |

- `validate` takes `version` (required). `confirm` may take
  `keep_approved_prices` (a boolean, `false` when left out). `reject`
  takes `reason` (required, up to 500 characters); `abandon`, `cancel` and
  `resume` may take one.
- Validating also needs the `approve` permission to go straight to
  `approved` when something needs an approval: the call itself needs only
  `update`, and the answer is `waiting_approval` when the caller may not
  approve. `confirm` needs `confirm` and works on an approved sale only, so
  it never needs `approve`.
- The list filters on `status` (one status or a list), `customer_id`,
  `number` (prefix), and `from_date` / `to_date` (`Y-m-d`, the days the sales
  were created, both included, in the organization's timezone), sorts by `created_at` or `number`, and pages with a
  cursor (`per_page` up to 100).
- The settings render no model, so both calls answer `200` with a body, and
  `?response=` has no effect on them. `PUT` takes `default_mode` (required,
  one of the three modes) and creates the row on the first write. Both answer
  `{"data": {"default_mode": "…", "modes": [...]}}`, where `modes` lists the
  three modes with their `code`, `invoicing` and `delivery`. A sale already
  written keeps its mode.
- A sale renders with the includes `lines`, `customer` and `transitions`; a
  line with the include `price_level` (`include=lines.price_level`).
  It shows `mode`, `invoicing` and `delivery` (the last two
  derived from the mode), `required_payment_percent`, `payment_due_date`,
  `due_date` (read only: the date that applies now, the sale's own else its
  customer's, empty for a sale paid at once; dates as `Y-m-d`) and
  `approval_reasons`.
  Amounts are decimal strings of the sale's currency. A line's `tax_result`,
  the kept calculation, renders with its amounts as decimals too
  (`TaxInterface::presentResult()`); it stays in minor units in the database.
- Lines and transitions have no permission of their own: they are reached
  through their sale.

## Permissions

The policies declare the permissions (`#[Permissions]`). `sale_setting` has
only `view` and `update`: the settings are always those of the current
organization, so there is no list, create or delete. `sale_sale` has `view`,
`create`, `update`, `approve`, `confirm`, `cancel` (`resume` uses `cancel`),
`keep_approved_prices` (confirming with `keep_approved_prices: true`) and
`change_sources`.
`update` covers writing the draft and the gestures that move it back and forth
(validate, reopen, abandon); `approve` covers approving and
rejecting. A sale is never deleted, so there is no `sale_sale.delete`.
`sale_sale` also carries the fulfillment gestures: `create_fulfillment`,
`update_fulfillment`, `delete_fulfillment`, `prepare_fulfillment` (ready and
back to draft), `complete_fulfillment` and `cancel_fulfillment`; reading fulfillments is
`sale_sale.view`. It carries the return gestures too: `create_return`,
`update_return`, `delete_return`, `complete_return` and `cancel_return`.
`sale_line`, its sources, `sale_fulfillment`, `sale_return` and
`sale_transition` have no policy and no permission. See
[IAM permissions](../iam/permissions.md).

## Refusals

Every business refusal is a `SaleException`, answered as a 422 with the
translated message. Each message gives its way out. A refusal met while confirming an approved sale adds that the sale is locked
and must be reopened to be changed.

| Situation | Way out |
| --- | --- |
| Customer deleted since, or sent but gone. | Choose another customer, or leave it out for the walk-in customer. At confirmation: reopen, then choose another. |
| Customer inactive, when the draft is written, validated, approved or confirmed. | Reactivate the customer, or sell to another one. |
| A line at another level than the customer's own, for an item priced there (named by SKU and unit). | Sell those items at the customer's level, or change the customer's level. |
| Price level of a line gone since (named by SKU and unit). | Choose another one. |
| Price level outside the functional currency. | Choose a level in the functional currency, or change the customer's level. |
| Items not in the organization (named by line position). | Remove those lines. |
| Items inactive. | Reactivate them, or remove them. |
| Services. | Remove them. |
| Unit outside the item's unit group. | Choose a unit of the group. |
| No price at the line's level in that unit (named by SKU, unit and level). | Set the price, or choose another level or unit. |
| The amount sent is not the price the catalog holds now (named by SKU, unit and level). | Read the prices again, then send the draft. |
| An item and unit on several lines. | Put each on one line. |
| A line amount or total too large. | Lower the quantity, or split the sale. |
| Replacing a sale that is not a draft. | Reopen it if it waits for approval, is rejected or approved, then change it. |
| Version differs from the one read. | Read it again, then send. |
| A gesture the status does not allow. | The message lists the gestures the status allows; none for a final status. |
| Share under 100 % (a credit) for the walk-in customer, when the draft is written, or at validation. | Choose a named customer, or require 100 % payment. |
| A credit with no due date: none on the sale, and the customer's is empty or past. | Type a due date on the sale, set one on the customer, or require 100 % payment. |
| The due date typed on the sale has passed since the draft was written (at validation). | Type a due date from today on the draft. |
| Emptying the customer's due date while credit sales follow it (waiting for approval, approved, active or cancelling, with no date of their own). | Keep a date on the customer and move it instead of emptying it; confirmed sales cannot be changed. |
| Confirming an approved credit whose due date that applies has passed. | The message adds that the sale is locked: reopen it, type a due date from today on, validate again. |
| At validation or approval, a catalog price moved since the draft was written (names SKU, unit, level, written and current price). | Take the new prices into the draft, reopening it if it waits for approval, then validate again. |
| At validation or approval, an item, level or price no longer sellable, or a tax that changes an amount. | As at confirmation, without the locked sale. |
| At confirmation, a catalog price moved since the approval, at the line's level or at the customer's new level (names SKU, unit, level, approved and current price). | Confirm with `keep_approved_prices: true` (needs `sale_sale.keep_approved_prices`) to sell at the approved prices, or reopen the sale to take the new ones. |
| Amounts changed since the calculation, by a tax (names SKU and unit code). | Reopen the sale, read it again, validate it, then confirm. |
| Sources sent in `progress_billing`, or preferred sources in another mode. | Send the other kind, or leave them out. |
| Sources on an item that tracks no stock; a warehouse deleted or inactive. | Remove those sources; choose an active warehouse. |
| Sources or preferred sources adding up to more than the line; at validation or on a change, tracked lines not wholly sourced. | Fix the quantities of the sources. |
| The stock does not cover the sources (names line, warehouse, asked and available). | Take the goods from other warehouses or lots, or receive stock. |
| Changing sources in a status that no longer allows it, in `progress_billing`, or dropping what a source delivered or a ready fulfillment holds. | Keep each of those warehouses with at least that quantity. |
| A fulfillment on a sale not active, or on a `counter` sale; a gesture its status does not allow. | Confirm the sale first; a `counter` sale was handed over at confirmation. |
| A fulfillment line without a warehouse for a tracked item, outside the line's sources (`bill_and_hold`), or over what is left to deliver. | Name the warehouse, take from the sources, lower the quantity. |
| A loss over what its line hands over, or over what it took from the lot named. | Lower the quantity lost, name another lot, or leave the lot out. |
| Cancelling a sale whose goods moved in the stock. | None yet, even once they all came back: waits for the correction of the sale. |
| Cancelling a fulfillment some of whose goods came back. | Cancel the return first. |
| A return on a sale not active; a gesture its status does not allow. | None: a sale not active delivers nothing. |
| A return taking back more than was delivered and has not come back, or than the delivery or lot it names has left. | Lower the quantity, name another one, or none. |
| A return line without a warehouse for goods that enter the stock, with one for an item that tracks none, or with an inactive one. | Name an active warehouse, or leave it out. |
| In `bill_and_hold` or `counter`, a return to a warehouse that would be the line's 21st. | Name one of its 20 warehouses. |
| Cancelling a return whose goods left the stock since, or are blocked for something else. | Record a fulfillment of the same quantity: the sale owes them again. |
| Cancelling a return whose goods were delivered again, or that a ready fulfillment or another line of the sale holds. | Cancel that fulfillment, take it back to draft, or change the sources of that line, first. |

The tax engine may also refuse with a `TaxException` when the taxes of a line
cannot be calculated; see the [tax module](tax.md).

## Left for later slices

- Charges. The amount is typed; a charge has a tax profile or none and goes
  through the same calculation as a line. A charge may be added to a confirmed
  sale: what that means once the single invoice of the modes that invoice at
  confirmation exists is settled then.
- Taxes chosen by context, such as Benin's AIB depending on the customer: a
  `tax_rules` layer selecting the profiles of a sale before calculation. Until
  then each line takes the profile of its item and keeps the profile used.
- Invoices, with document-level rounding (per invoice and rate) on top of the
  per-bracket rounding; then payments and their allocation; then fulfillment
  taking stock out, which needs both to check the paid share; then credit
  notes, refunds and adjustments. Returns create no credit note yet.
- A payment belongs to the customer who paid, not to a sale or an invoice.
  Allocations apply it to invoices: one payment may settle several invoices,
  one invoice may be settled by several payments, and what is left
  unallocated is an advance. The paid share of an invoice and the available
  amount of a payment are derived from the allocations, never kept as a
  balance of their own. Allocations exceed neither what the payment has
  available nor what the invoice still owes.
- Completing a fulfillment will check the paid share once payments exist.
  Goods coming back after a delivery done right go through a return, never
  through an edit of a completed fulfillment; cancelling one only erases a
  delivery that never happened, and one with a completed return is not
  cancelled.
- Corrections stay distinct: a credit note corrects an invoice, a return
  takes back delivered quantities, a refund is money actually given back,
  and reversing a payment voids a mistaken one without claiming a refund.
- Sales outside the functional currency, services, discounts. Before services
  are sold, master needs unit groups for time and count (hour, day, session):
  it has none today.
- A customer wallet with a credit limit set by the organization. Below that
  limit, a credit to the customer is granted without approval; going over
  the limit, or past the due date, is what needs an approval. Today every
  credit needs one.
- A confirmed sale of an inactive customer is still delivered, invoiced and
  paid, and credit notes, returns and refunds stay possible. Stopping the
  deliveries of a customer who does not pay is a separate, deliberate hold (a
  credit hold), to come with the customer wallet, not the inactive flag.
- Giving up what remains to deliver closes a sale early; it then becomes
  `completed` by itself. A mark on the sale says a remainder was given up, and
  each line keeps the quantity given up; it is not a status. In the modes
  that invoice at confirmation that remainder is already invoiced, so giving it up goes
  through a credit note. Giving up everything when nothing was delivered is a
  cancellation, not an early close.
- In `progress_billing` a service must be delivered too, otherwise it
  is never invoiced.
- The payment methods an organization may use are a natural choice feature
  for plans.
