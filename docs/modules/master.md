# Master module

## Notes

Notes are organization-scoped and use the current organization member as their
author identity. Every authenticated member may list and create notes; results
are filtered by visibility. Private notes are visible only to their author,
mentioned notes to their author and mentioned members, and organization notes
to all members.

Authors may edit their note content and display metadata, while deletion is
available to the author or members with master_note.delete. Pinning a private
note is an author action; pinning collective notes requires master_note.pin.
Mention management requires master_note.mention and is available only for
mentioned notes. Initial member mentions are accepted when creating a
mentioned note, or when promoting a private note to mentioned visibility.
Promoting a note to organization visibility requires
master_note.visibility_organization.

Visibility can move from private to mentioned or organization only once. A
mentioned note must have at least one active member mention, and collective
visibility cannot later be reduced or changed.

Note responses offer `?include=replies` (filtered with the same visibility
rules as note lists) and `?include=mentions` (`member_id`, `mentioned_at`,
`read_at`). The former `include=children` name is gone and now answers `422`.
Each include renders at most 100 rows per note. A deleted reply renders only
`id`, `parent_id`, `position`, `deleted` and `deleted_at`, and an empty
`mentions` or `replies` key when included through `replies.mentions` or
`replies.replies`. `replies_count` renders on the note list only.
Mention rows carry the organization identifier and database constraints reject
links to notes or members from another organization, including writes that
bypass the note service. Historical note and member identities remain indexed
so those tenant constraints continue to protect soft-deleted records.

The Master module owns shared reference data used by business modules.

## Currencies

Currencies are identified by code and precision. The `MasterInterface` exposes
lookup plus conversion to and from minor units. Currency data is globally
cached because currencies are not currently tenant-owned.

A currency stores no name. `CurrencyResource` renders `name` from the ISO 4217
code with the ICU data of ext-intl, in the request locale, and falls back to the
code when ICU does not know it. The `name` filter of `GET /v1/master/currencies`
matches the start of that localized name; currencies cannot be sorted by name.

## Units

Unit groups define a base unit (`ratio = 1`). Other units store a ratio relative
to that base. Conversion uses BCMath and returns decimal strings to avoid
floating-point money/quantity drift. Units can be system-wide (`organization_id
is null`) or organization-specific.

Unit list responses load the group only with `include=group`, including when
sorting by group. With `?response=resource`, the upsert returns the unit group,
and its units with `include=units` (or `include=units.group`). An included
group lists its builtin units and the current organization's own units, at most
100 per group. Organization
predicates qualify the units table to avoid ambiguous columns in the group
join; deleted groups are excluded from that join.

`UnitService::upsert` updates a unit group and its units transactionally, then
rewarm the relevant cache after commit. System groups and another
organization's groups are protected by request validation and service checks.
The upsert needs `master_unit.create` when it creates a group or a unit without
`id`, and `master_unit.update` when it renames a group or changes a unit with
`id`; a payload doing both needs both.

## Labels

`InteractsWithLabels` provides grouped polymorphic label attachment, detachment, synchronization,
and scopes for any/all/none of a label set. A model that uses labels must use
`Lahatre\Master\Traits\InteractsWithLabels` and expose a persisted `organization_id`:

```php
use Illuminate\Database\Eloquent\Model;
use Lahatre\Master\Traits\InteractsWithLabels;

class ProductVariant extends Model
{
    use InteractsWithLabels;
}
```

The persisted organization must be non-empty and match the active organization;
system or organization-less models cannot be labeled. Relation loading requires
an active organization context, including eager loading; write operations also
validate the persisted model through the label service. Label values and groups are
normalized, operations are transactional, and detaching a label does not delete
the label itself. The label write methods return `void`; reload the `labels` relation
explicitly when the updated collection is needed.

Labels expose organization-scoped list, batch creation by group, value update,
reorder, and safe-delete routes. `POST /v1/master/labels` accepts a payload shaped
like `{"labels":{"status":["active","inactive"],"color":["red"]}}`.
Groups are 2-50 character identifiers and label values are limited to 50
characters. `GET /v1/master/labelables/{labelable_type}/{labelable_id}/labels` reads the
labels attached to a model that uses `InteractsWithLabels`; it resolves the morph type from
the registered morph map and requires the labelable model's `view`
permission. A label cannot be deleted while pivot links still reference it.
