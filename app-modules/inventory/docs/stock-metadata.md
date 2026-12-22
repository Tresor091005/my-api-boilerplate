# Stock metadata

Inventory metadata has separate ownership:

- `transaction.metadata` describes the business operation as a whole;
- `movement.metadata` describes one persisted event in that operation;
- `stock_metadata` describes the physical lot created by an inbound operation;
- `stock_metadata_snapshot` records the lot metadata at the moment an outbound movement consumes it.

`movement.metadata` is never implicitly merged into stock metadata.

## Creation rules

- `IN`: optional `stock_metadata` populates the new stock lot.
- Positive adjustment: optional `stock_metadata` populates the new adjustment lot.
- Negative adjustment: no lot is created, so stock metadata has no effect.
- `OUT`: the caller does not provide stock metadata; the service snapshots the current lot metadata.
- Transfer: destination lots inherit the source lot metadata.
- Reversal of `OUT`: the new inbound lot uses the outbound `stock_metadata_snapshot`.

## Updating a lot

Stock metadata can be replaced independently of transactions:

```http
PATCH /v1/inventory/stocks/{stock}
Content-Type: application/json

{"metadata":{"batch":"B-123","status":"quarantine"}}
```

The endpoint changes only `metadata`. It does not change quantity, cost, currency, expiration, item, location, or unit. Sending `metadata: null` clears it. It answers `204` by default; `?response=resource` returns the updated stock.

## Correcting the expiration of a lot

The expiration of a lot is completed or corrected with its date, or marked as
unknown:

```http
PATCH /v1/inventory/stocks/{stock}/expiration
Content-Type: application/json

{"expiration_date":"2027-01-31"}
```

```json
{"expiration_unknown": true}
```

The lot keeps the last change in `expiration_changed_at` and
`expiration_changed_by` (a member role); sending the value it already has changes
nothing. Movements already recorded keep the date they were made with, and so do
the lots transferred from this one. It takes the same permission as the metadata,
`inventory_stock.update`, and answers `204` by default. A lot whose item does not
expire is refused: make the item expirable first.
