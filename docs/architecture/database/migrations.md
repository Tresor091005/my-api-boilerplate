# Migration conventions

This document defines the rules for creating and managing PostgreSQL database
migrations.

## General principles

- **Database engine:** The project uses PostgreSQL exclusively.
- **Grouping:** Group logically related table creations, such as `users`,
  `password_reset_tokens`, and `sessions`, in one migration file for clarity.

## Table structure

- **Table names:** Use plural names, for example `users` and `job_postings`.
- **Primary keys:** Always use UUIDs: `$table->uuid('id')->primary();`.
- **Foreign keys:** Use `$table->foreignUuid('user_id')`. When adding a
  constraint, specify the table explicitly with `->constrained('users')`.
- **Polymorphic relations:** Use `$table->uuidMorphs('commentable');`.
- **Soft deletes:** Use `$table->softDeletes();` on relevant models.
- **Indexing:** Every foreign key (`foreignUuid`) must have an index
  (`->index()`). Frequently filtered columns, such as statuses and
  publication dates, must also be indexed.

## Column types

- **Text:** Use `text()` for short and long text fields to benefit from
  PostgreSQL optimizations. For short, fixed-length identifiers, such as ISO
  4217 currency codes, `string(length)` is acceptable.
- **Dates and times:** Use `timestamp()` for instant values whose columns end
  in `_at`. Use `date()` for civil calendar values whose columns end in
  `_date`; do not add a fake time or timezone to a civil date. See the [date
  and time conventions](../date-time-conventions.md).
- **JSON:** Always use `jsonb()` for query performance.
- **Numbers:** Use `integer`/`unsignedInteger` for standard integers,
  `bigInteger`/`unsignedBigInteger` for very large integers, and `decimal` for
  precision values.
- **Indexes:** Add `->index()` to frequently queried columns. Use `->unique()`
  for uniqueness constraints, including composite constraints.

## Constraints

- **Nullable versus default:** Never use `->nullable()` and `->default()` on
  the same column. A column is either nullable or has a default value, not both.

## Who and when

Decided 2026-12-22. A member acts under one member role at a time (the
function their token selects), so a gesture is recorded with the member role:
it says who acted and under which function, and the member follows from it.

- **When:** a change of state stores its date as `<gesture>_at`
  (`ready_at`, `completed_at`, `cancelled_at`).
- **Who:** beside it, `<gesture>_by` stores the member role that made the
  gesture (`ready_by`, `completed_by`, `cancelled_by`). A row that is the
  gesture itself (a transition, an invitation, an uploaded file) uses
  `created_by` with its `created_at`.
- **Column:** every `*_by` is a nullable foreign key to `iam_member_roles`, set
  to null on delete, and indexed (partially, `WHERE deleted_at IS NULL`, on a
  soft-deletable table):

```php
$table->timestamp('completed_at')->nullable();
$table->foreignUuid('completed_by')
    ->nullable()
    ->constrained('iam_member_roles')
    ->nullOnDelete();
```

- **Person, not gesture:** `member_id` names a person the row concerns or
  addresses (a note mention), never who acted. A right that follows the person,
  such as only the creator of a sale draft replacing it, is checked with
  `authContext()->isMemberOf($row->created_by)`, so it holds under any of the
  member's roles.
- **Inventory** records no author. The module that orders a transaction owns
  the gesture, names it in `reference_type`/`reference_id`, and adds the
  gesture's own id to the transaction `metadata` when several gestures share
  one reference (`sale_transition_id`, `sale_fulfillment_id`).
- **Out of scope:** ordinary create and update history goes to the future
  activity log, not to per-table columns.

`tests/Feature/Architecture/DatabaseIntegrityTest.php` refuses a `*_by` column
that does not reference `iam_member_roles` or has no `<gesture>_at` beside it.
The detailed rule lives in `.ai/rules/persistence-tenancy.md` ("Who and
When").
