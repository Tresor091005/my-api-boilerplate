# Shared module

The Shared module contains infrastructure used by multiple modules and owns no
business aggregate.

It provides:

- `AssertionException` and shared exception contracts;
- UUID/factory traits and the shared authenticatable model;
- deterministic cursor pagination;
- handle and SKU generation;
- model discovery and morph-map caching;
- PostgreSQL-backed, organization-scoped business numbering;
- transaction locks and database-enforced caps on the number of children of a parent;
- `Decimal`, small helpers for decimal numbers kept as strings (significant places, trailing zeros);
- `ProportionalSplit`, takes amounts held for a quantity piece by piece without losing a minor unit (see its [spec](../../app-modules/shared/docs/specs/proportional-split.md));
- `GenerationalCache`, a cache whose groups are invalidated by writing a new generation instead of deleting keys (see its [README](../../app-modules/shared/src/Support/GenerationalCache/README.md));
- module-aware/native Artisan generator overrides;
- generator architecture support and shared test helpers;
- an enum-based state machine for domain-owned workflows.

Shared code must remain independent of business modules. If a business rule is
added here, it should first be expressed as a public contract or moved to the
owning module.

## State machine

The shared state machine defines which events can move a domain object from one
state to another. The domain module owns its state and event enums, the graph of
allowed transitions, authorization, persistence, and transition audit data.
The shared implementation changes only an in-memory actor; it does not save a
model or retain a history.

Define transitions while constructing the machine, then call `freeze()` before
sharing it. Creating the first actor also freezes the machine automatically.
After freezing, neither the machine nor a `State` obtained from `getState()` can
register another transition. A `State` does not track an actor's current state;
it resolves a transition from the fixed graph, and guard results can vary with
the context supplied. Each actor retains its own state and context.
During definition, `from()` selects the source state for subsequent
`addTransition()` calls; it does not change an actor's state.

### Define a workflow

The following example shows an order workflow. Both states and events are
enums; every case of the state enum is registered automatically. These example
types belong in the order module, not in `shared`:

```php
enum OrderStatus: string
{
    case Pending = 'pending';
    case Updating = 'updating';
    case Rejected = 'rejected';
    case Completed = 'completed';
    case Cancelled = 'cancelled';
    case Deleted = 'deleted';
    case AwaitingApproval = 'awaiting_approval';
    case Approved = 'approved';
    case Unapproved = 'unapproved';
}

enum OrderEvent: string
{
    case PreUpdate = 'pre_update';
    case SubmitForApproval = 'submit_for_approval';
    case Reject = 'reject';
    case Confirm = 'confirm';
    case RevertToPending = 'revert_to_pending';
    case Delete = 'delete';
    case Cancel = 'cancel';
    case Approve = 'approve';
    case RequestChanges = 'request_changes';
}
```

The order module defines the graph in its provider and freezes the machine
before registering it as a singleton. The binding name keeps this workflow
distinct from other state machines:

```php
use Lahatre\Shared\StateMachine\StateMachine;

$this->app->singleton('order.state.machine', static fn (): StateMachine =>
    StateMachine::define(OrderStatus::Pending, OrderEvent::class)
        ->from(OrderStatus::Pending)
            ->addTransition(OrderEvent::PreUpdate, OrderStatus::Updating)
            ->addTransition(OrderEvent::Reject, OrderStatus::Rejected)
            ->addTransition(OrderEvent::Confirm, OrderStatus::Completed)
        ->from(OrderStatus::Updating)
            ->addTransition(OrderEvent::RevertToPending, OrderStatus::Pending)
            ->addTransition(OrderEvent::SubmitForApproval, OrderStatus::AwaitingApproval)
            ->addTransition(OrderEvent::Delete, OrderStatus::Deleted)
        ->from(OrderStatus::Rejected)
            ->addTransition(OrderEvent::RevertToPending, OrderStatus::Pending)
            ->addTransition(OrderEvent::Delete, OrderStatus::Deleted)
        ->from(OrderStatus::Completed)
            ->addTransition(OrderEvent::Cancel, OrderStatus::Cancelled)
        ->from(OrderStatus::AwaitingApproval)
            ->addTransition(OrderEvent::Approve, OrderStatus::Approved)
            ->addTransition(OrderEvent::RequestChanges, OrderStatus::Unapproved)
        ->from(OrderStatus::Unapproved)
            ->addTransition(OrderEvent::PreUpdate, OrderStatus::Updating)
        ->from(OrderStatus::Approved)
            ->addTransition(OrderEvent::Reject, OrderStatus::Rejected)
            ->addTransition(OrderEvent::Confirm, OrderStatus::Completed)
        ->freeze()
);
```

`Cancelled` and `Deleted` have no outgoing transitions, so they need no
`from()` call. The approval path is reachable through `SubmitForApproval`, and
`RequestChanges` returns an order to the update path through `Unapproved`.

`freeze()` validates the graph and prevents subsequent calls to `from()`,
transition registration, or `State::on()`, including on a `State` reference
obtained before freezing. A rejected change throws `StateMachineException`.
Guards must read only their provided context and must not capture mutable
request or tenant state. The definition can then be shared across requests and
jobs, while each `actor()` call creates an independent, mutable actor.

### Apply a transition

Create an actor at the model's current enum state (cast `status` to
`OrderStatus` on the model). A domain service should reload and lock a
persisted object within its transaction before checking a race-sensitive
transition:

```php
DB::transaction(function () use ($orderId): void {
    $order = Order::query()->lockForUpdate()->findOrFail($orderId);

    /** @var StateMachine $machine */
    $machine = app('order.state.machine');
    $actor = $machine->actor(state: $order->status);

    $result = $actor->trigger(OrderEvent::Confirm);
    $order->status = $result->to;
    $order->save();

    // Persist any transition audit record in this same transaction.
});
```

`trigger()` returns a `TransitionResult` with `event`, `from`, and `to`, and
updates the actor in memory. `can()` checks the same graph without changing
state. An unavailable transition throws a translated `StateMachineException`
with the attempted event, current state, and allowed events. A service can
instead pass `onFailure: fn (TransitionFailure $failure): Throwable => ...` to
`trigger()` to throw a domain-specific exception. Authorize the operation
and enforce domain invariants in the owning module.

Transitions may also have side-effect-free guards. Guards read a context whose
class the machine declares in `define()`, without values: every actor then
receives a complete instance, so each value is explicit where the actor is
created and a missing or misspelled value fails at construction rather than in
a guard. `actor()` and `setContext()` throw `StateMachineException` when the
context is missing or of another class, or when the machine declares no context
(its guards then receive `null`). `setContext()` replaces the whole context and
`getContext()` returns it. Values a workflow usually starts with belong to a
named constructor of the context class, not to the machine.

Multiple transitions can use the same event; the first guard that accepts the
actor's context determines the target. `availableTransitions()` returns only
that effective transition for each event, even when later guards for the same
event also accept the context. `can()`, `availableTransitions()` and `trigger()`
all read the actor's stored context; call `setContext()` to evaluate or apply a
transition with other values:

```php
final readonly class OrderTransitionContext
{
    public function __construct(public bool $isReady) {}
}

$machine = StateMachine::define(OrderStatus::Pending, OrderEvent::class, OrderTransitionContext::class)
    ->from(OrderStatus::Pending)
    ->addTransition(
        OrderEvent::Confirm,
        OrderStatus::Completed,
        static fn (OrderTransitionContext $context): bool => $context->isReady,
    )
    ->addTransition(
        OrderEvent::Confirm,
        OrderStatus::Rejected,
        static fn (OrderTransitionContext $context): bool => !$context->isReady,
    )
    ->freeze();

$actor = $machine->actor(OrderStatus::Pending, context: new OrderTransitionContext(isReady: false));
$actor->availableTransitions()[0]->target; // OrderStatus::Rejected
$actor->setContext(new OrderTransitionContext(isReady: true));
$actor->trigger(OrderEvent::Confirm); // to OrderStatus::Completed
```

Guards are evaluated for each check, so they should not perform persistence or
other side effects. The domain service owns the transaction and any durable
state change.

## Transaction locks and child limits

`TransactionLock::acquire(...$keys)` takes PostgreSQL advisory locks held until
the current transaction ends. They lock a key, not a row: only code asking for
the same key waits, and nothing is written. `TransactionLock::acquireShared(...$keys)`
takes the same keys in shared mode: shared holders do not wait for each other,
but an exclusive request waits for them and they wait for an exclusive holder
(readers share, writers take the key alone). Both refuse to run outside a
transaction, take several keys in sorted order so two transactions cannot
deadlock, and wait at most `TransactionLock::WAIT` (5 s) before failing. Use them
instead of calling `pg_advisory_xact_lock` or `pg_advisory_xact_lock_shared`
directly; keep a few keys per transaction, since PostgreSQL's lock table has a
fixed size.

`config/child-limits.php` is the single list of how many children a parent
row may have, by child table and foreign key;
`null` means no limit, on purpose. `['max' => n, 'where' => 'sql']` only counts
the children meeting the condition: the notes of a record without their
replies (`parent_id IS NULL`), or the root folders of an organization with
`organization_id` as the key. PostgreSQL enforces every number, so no
service has to: `child-limits:sync` attaches two triggers per declared key and
runs by itself after every `migrate`, even when nothing is pending, so deploys,
`migrate:fresh` and the test database follow the file. `child-limits:sync
--check` only reports the differences; a test runs it.

- After an insert statement, once per parent touched in sorted order, the
  trigger takes the advisory lock `child-limit:<table>.<key>:<parent>` (the key
  format `TransactionLock` uses), then fails if a child meeting the condition
  exists at rank `max`.
  It probes at most `max` rows, never counts them all. Bulk inserts, raw SQL and
  imports are covered alike.
- After an update that moves a child to another parent, restores it
  (`deleted_at` back to null) or makes it meet the condition, the same check
  runs for the new parent.
- The error is a check violation with the message
  `child_limit:<table>.<key>:<max>`; the exception handler turns it into a 422
  `ChildLimitException`. Services that call the database directly receive the
  `QueryException`; `ChildLimitException::fromQueryException()` reads it.
- The check uses an index the table already has. The index may start with
  `organization_id` or, for a polymorphic key, its `*_type` column before the
  key: children of one parent share both, so the check filters on them too and
  counts the same rows. A partial index serves only if each part of its
  condition is one the check applies (`deleted_at IS NULL`, the declared
  condition). The sync refuses an unknown column, a maximum below 1, an
  invalid condition and a key no index can serve; the trigger name carries a
  hash of what it runs, so any change replaces it. Changing a number needs no
  migration: edit the file,
  the next `migrate` replaces the triggers.
- The triggers depend on the columns they watch, so `migrate` drops them all
  before running migrations and puts them back afterwards: a migration may
  drop, retype or rename a limited key or `deleted_at` freely. Until a failed
  `migrate` is run again successfully, no limit is enforced; `--check` shows it.
  `--pretend` touches nothing, and concurrent syncs wait for each other.
- Limits per organization (`organization_id` as the key) work the same way;
  the root folders of the library are one.

Every parent to children relation of the models is declared there, with a
number or `null`, including the `children()` of the tree package; an
architecture test fails on a relation left out, and
another runs `--check`. Numbers follow Shopify where it has one: 2 048
variants per product, 3 options per variant, 250 for the lists attached to a
record (option values, files, labels), 30 items per bundle; 50 categories per
product, 20 roles per member or invitation, 20 notes per record.

## Generated identifiers

`HandleGenerator` creates a slug and chooses the next numeric suffix among
matching rows. It is a naming helper, not a concurrency guarantee: the owning
table must still enforce the relevant uniqueness constraint and race-safe write
path. `SkuGenerator` creates a readable date/random SKU and is likewise
unique-ish rather than a database identity mechanism.

## Business numbering

`BusinessNumberService::next($key)` generates a unique, human-readable sequence
for the active organization. Definitions live in
`shared/config/business-numbering.php`. The format supports only the system
tokens `{YEAR}`, `{YEAR2}`, `{MONTH}`, `{DAY}`, and `{SEQ}`. There are no
runtime placeholders or hidden scopes. The organization is always resolved by
`currentOrganizationId()` and is never accepted as an argument.

The service writes `shared_business_number_counters`, which makes the Shared
module's ownership explicit. It increments the counter with one PostgreSQL
`INSERT ... ON CONFLICT DO UPDATE ... RETURNING` statement. Before incrementing,
it renders the configured format with the current date, using `0` in place of
`{SEQ}`. This rendered value is stored as
`number_identity`, and its SHA-256 hash is indexed with `organization_id`.
Different keys that render the same number identity intentionally share one
counter. A format change creates a different sequence, while restoring a prior
format resumes its previous sequence.

The reset period is encoded in the visible format. `yearly` requires `{YEAR}`
or `{YEAR2}`, `monthly` also requires `{MONTH}`, and `daily` also requires
`{DAY}`. Additional date tokens are allowed and become part of the visible
number identity. This prevents a reset from producing a number that has already
been displayed.

The statement uses the current Laravel connection and therefore participates in
an existing transaction. A number consumed outside the surrounding business
transaction can leave a gap when the business operation later fails; this
primitive guarantees atomicity and uniqueness, not legal gapless numbering.
