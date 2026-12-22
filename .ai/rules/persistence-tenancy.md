---
paths:
  - app/Support/**
  - app/Http/Requests/**
  - app-modules/*/src/**
  - app-modules/*/database/**
  - database/**
---

# Persistence and Tenancy

This rule applies to every application-layer database query, not only to SQL
written in Services. It includes queries in Assertions, Rules, Form Requests,
Models, Jobs, Support classes, and other application code.

## Query Boundaries

- Make the tenant boundary of every read and write locally provable. Constrain by `organization_id`, apply an explicit system-plus-tenant rule, or query through an already authorized and constrained parent.
- For tenant-scoped query builders, add the `organization_id` predicate before relation or business predicates. Tenant-aware indexes should likewise put `organization_id` first unless a documented cross-tenant or non-tenant access pattern requires another leading column.
- `organization_id` has no universal global scope in this application. Do not
  assume tenant filtering merely because a query uses Eloquent.
- An Eloquent query may rely on `SoftDeletes` only when the queried model actually uses the trait and the default non-deleted behavior is intended. Raw SQL, joins, aggregates, subqueries, and `DB::table()` calls must add every relevant `deleted_at` boundary explicitly.
- UUIDs are identifiers, not authorization boundaries.
- Cursor pagination must use deterministic ordering. Whitelist sort fields in Data, append a unique tie-breaker when needed, and prefer `stableCursorPaginate()` for the standard `sort_by`, `sort_order`, `per_page`, and `cursor` filter quartet.

## Service Query Policy

- Never issue a query or trigger lazy loading in a loop when the required rows can be fetched in one bulk lookup. Extract unique identifiers, query once, and key the result for in-memory matching.
- Prefer bulk `insert`, `upsert`, `update`, `delete`, relation `sync`, or chunked processing when they preserve readability and domain hooks are not required per model.
- Select only the columns and relations needed by the operation. Use eager loading to prevent N+1 reads and chunks or lazy cursors when a complete result set would be unsafe in memory.
- Align high-value query predicates and ordering with existing indexes. Add or change indexes through migrations, including partial, composite, tenant-aware, or soft-delete-aware indexes when appropriate.
- PostgreSQL-specific SQL, expressions, partial indexes, CTEs, window functions, or locking may be used when they provide a clear atomicity or performance benefit. Keep bindings parameterized, preserve tenant and soft-delete boundaries, and cover the behavior with tests.
- For non-obvious performance work, validate the expected gain with the query shape, production-like cardinality, or `EXPLAIN`/`EXPLAIN ANALYZE`; do not add database-specific complexity for a hypothetical micro-optimization.
- Prevent check-then-write races with database constraints, atomic statements, or row locks. Keep the protecting check and write in the same transaction.
- Take advisory locks only through `Lahatre\Shared\Support\TransactionLock::acquire()` (or `acquireShared()` for readers), never with raw `pg_advisory_*` calls or session-level locks.
- Cap the number of children of a parent in `config/child-limits.php` only (child table, foreign key, maximum, maximum with a `where` condition, or `null`); the check uses an existing index, never one added for it; PostgreSQL triggers synced by `child-limits:sync` enforce it on every write path. A request `max:` rule only limits one payload and reads the same entry. Do not add service-side counts for these caps.
- Sort inputs come from a Data whitelist, never directly from request values. For custom cursor ordering, write the explicit `orderBy()` chain and finish with `cursorPaginate()`.

## Who and When

A member acts under one member role at a time, so a gesture is recorded with
the member role, which also gives the member. Decided 2026-12-22.

- A change of state records its date as `<gesture>_at` (`ready_at`,
  `completed_at`, `cancelled_at`) and its author as `<gesture>_by` beside it.
  A row that is the gesture itself (a transition, an invitation, an uploaded
  file) uses `created_by` with its `created_at`.
- Every `*_by` column is a nullable foreign key to `iam_member_roles`, never to
  members or users, with `nullOnDelete()` and an index (partial on a
  soft-deletable table). `DatabaseIntegrityTest` guards the target and the
  `_at` sibling.
- A right that follows the person, such as only the creator of a sale draft
  replacing it, compares members through `authContext()->isMemberOf($memberRoleId)`,
  so it holds under any of their roles. Policies stay query-free: such a check
  belongs to a service or an Assertion.
- `member_id` names a person the row is about or addressed to (a mention), not
  who acted. A module that cannot reach IAM, such as master's note visibility,
  keeps the member it needs to filter on.
- Inventory records no author on its transactions: the module that orders a transaction owns the
  gesture, names it in `reference_type`/`reference_id`, and adds the gesture's
  own id to the transaction `metadata` when several gestures share one
  reference (`sale_transition_id`, `sale_fulfillment_id`). The one gesture
  inventory owns, correcting the expiration of a lot, keeps its pair on the lot
  (`expiration_changed_at`, `expiration_changed_by`).
- Ordinary create and update history belongs to the future activity log, not
  to per-table columns.

## Models

- Declare the table name explicitly and limit `$fillable` to writable fields.
- Cast all meaningful business columns explicitly. Cast `id` and foreign IDs to
  `string`, booleans to `boolean`, enums to their enum class, timestamps to
  `immutable_datetime`, and civil dates with a date-only cast.
- Type every relationship. Use `Attribute` for accessors and mutators.
- Keep model organization predictable: traits, table and key metadata, fillable fields, casts, accessors/mutators, relationships, then scopes.

## Migrations

- Prefix business tables with the owning module name. Use `foreignUuid()` and `uuidMorphs()` where appropriate.
- Index foreign keys and enforce logical uniqueness in the database, including tenant and soft-delete conditions when they are part of identity.
- Treat every same-prefix `<name>_type` and `<name>_id` pair as a polymorphic
  schema contract. Keep the two columns adjacent, in either order, in at least
  one composite index; tenant or domain identity columns may precede the pair.
- Use `jsonb` for structured data and `text` for free text.
- Persist stock and inventory quantities in base units as PostgreSQL
  `bigint`, with a positive check and an explicit application-level maximum.
  Any exception must be documented in `config/model-integrity.php` and covered
  by the database integrity test.
- Give a change of state its `<gesture>_at` and `<gesture>_by` pair, the
  author a nullable `foreignUuid` to `iam_member_roles` with `nullOnDelete()`
  and an index; see "Who and When" above and
  `docs/architecture/database/migrations.md`.
- Apply production corrections through new migrations.
- Mandatory production reference data may be introduced by a migration; development and demo data belongs in seeders.

## Schema Audits

- Distinguish migration-source reviews from current-schema audits. For a
  migration review, inspect the proposed change, relevant migration history,
  schema tests, and consumers; a database connection is not a prerequisite
  for findings supported by source evidence.
- Before connecting, identify the effective connection target and environment
  from configuration without displaying credentials or full connection URLs.
  A Docker container or a local environment label does not prove that the
  database is local or isolated. If the target is unclear, pause database
  access and request clarification while continuing source review.
- Relevant read-only schema inspection of a verified local, non-shared or
  isolated test database is within review scope. Shared or production database
  access requires explicit authorization covering the target and operation;
  reuse authorization already given for that scope.
- For current-schema claims, inspect the identified, authorized database with
  read-only commands. In the project's Docker runtime, use
  `docker compose exec -T app php artisan migrate:status` for applied migration
  status and `docker compose exec -T app php artisan db:table <table>` for
  relevant tables. Use `db:show --counts --views` only when counts and a broader
  inventory are needed. Ensure the commands use the verified connection.
- Schema inspection does not authorize applying or rolling back migrations,
  seeding, or changing records. Run tests that mutate database state only
  against a verified isolated test database within the requested scope.
- Treat applied migrations and the live database schema as separate evidence:
  use Artisan database commands to establish what exists now, and migration
  files to explain how it got there or where a correction belongs.
- Do not infer a current column, index, foreign key, or constraint from an old
  migration, a migration `down()` method, model PHPDoc, or an un-applied
  migration.
- If access is unavailable or not authorized, continue the source review and
  report its supported findings. Label current-schema conclusions as
  unverified and identify the remaining check and required access. Do not
  claim a current-schema audit is complete without that evidence.

## Factories and Seeders

- Factories generate coherent test states and must resolve to their module models.
- Seeders are for development and demo data. Keep them idempotent, normally with `firstOrCreate()`, and do not put production-critical data in them.

## References

- `.ai/reference-examples/PersistenceQueryService.php.example` is the compact generation example for tenant-scoped queries, deterministic cursor ordering, bulk evidence loading, raw aggregate soft-delete boundaries, and a lock-protected check-then-write.
- `.ai/reference-examples/OrderService.php.example` shows a tenant-constrained bulk lookup, service-owned transaction, and evidence passed to an Assertion.
- `app-modules/inventory/src/Services/InventoryQueryService.php` shows explicit organization boundaries, PostgreSQL aggregate queries, eager loading, bulk resolution, and deterministic cursor pagination.
- `app-modules/inventory/src/Services/InventoryService.php` shows transaction-scoped inventory orchestration, batched reference resolution, and protected mutation steps.
- `app-modules/inventory/database/migrations/2026_07_17_160000_add_idempotency_to_inventory_transactions.php` shows a database constraint used to make retried operations safe.
