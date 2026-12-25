# Payload reference

## Common transaction shape

```php
[
    'idempotency_key' => 'unique-operation-key',
    'reference_type' => 'purchase_order', // optional
    'reference_id' => $referenceId,       // optional
    'transaction_type' => 'in|out|adjustment|transfer|block|release',
    'metadata' => ['source' => 'erp'],    // optional transaction metadata
    'movements' => [/* movement payloads */],
]
```

The complete operation examples live in [Movements](movements.md). This page records the field contract without duplicating those examples.

## Movement field rules

| Field | `IN` | `OUT` | Adjustment | Transfer | Block / release |
|---|---|---|---|---|---|
| `item_id`, `location_id`, `quantity`, `unit_code` | required | required | required | required | required |
| `type` | `in` | `out` | forbidden | forbidden | forbidden |
| `to_location_id` | forbidden | forbidden | forbidden | required | forbidden |
| `expected_quantity` | forbidden | forbidden | optional; the goods on hand the caller read | forbidden | forbidden |
| `total_cost`, `currency_code` | cost and currency required | forbidden | required for an increase where nothing is on hand; forbidden otherwise | forbidden | forbidden |
| `cost_breakdown` | optional; its counted parts add up to `total_cost` | forbidden | forbidden | forbidden; the piece that left is copied | forbidden |
| `expiration_date` or `expiration_unknown` | one of them for expirable / neither for non-expirable | forbidden | same as `IN` for an increase; ignored for decrease | inherited from source lot | forbidden |
| `stock_metadata` | initializes the new lot | forbidden | initializes an increase lot; ignored for decrease | forbidden; copied from source lot | forbidden |
| `strategy`, `stock_ids` | forbidden | optional / manual selection | optional / manual selection for decrease | optional / manual selection | optional / manual selection |
| `is_from_blocked` | forbidden | optional; takes the reference's blocked goods | forbidden | forbidden | forbidden |
| `leave_blocked` | forbidden | optional; read only with `is_from_blocked` | forbidden | forbidden | release only, optional |
| `link_id` | caller must not send | caller must not send | caller must not send | generated internally | caller must not send |

For `IN`, `currency_code` identifies the transaction currency. The service validates that the organization has enabled it, converts the cost to the organization's functional currency using the configured exchange rate, and stores the conversion snapshot in `exchange_metadata`.

For `OUT`, total cost, currency, expiration, and stock metadata are derived from the consumed lots rather than supplied by the caller. For an adjustment, quantity is the target final quantity, 0 included, and an increase costs the average of the goods on hand in the organization's functional currency. Transfers inherit cost and currency from the source lots.

## Reversal and preview

```php
$inventory->reverseTransaction($originalId, ['reason' => 'cancelled']);
$inventory->previewTransaction($payload, $errorKeyMap);
$inventory->previewReversal($originalId, ['reason' => 'cancelled'], $errorKeyMap);
```

See [Reversals](reversals.md), [Preview operations](preview.md), and [Validation error mapping](error-mapping.md) for the complete behavior.
