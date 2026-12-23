# Reversals

A reversal is a new ledger transaction. It never rewrites the original transaction and never directly restores the original stock row's `remaining` value.

```php
$reversal = $inventory->reverseTransaction(
    originalTransactionId: $transaction->id,
    metadata: ['reason' => 'order_cancelled'],
);
```

Supported transformations:

- Original `IN` becomes a manual `OUT` against the original stock lot.
- Original `OUT` becomes a new `IN` using the movement's persisted quantity, exact total cost and its breakdown, currency, and `stock_metadata_snapshot`, with the expiration of the lot it left.
- Original `OUT` taking blocked goods (`is_from_blocked`) becomes a new `IN` whose lot is blocked again for the same reference, recorded as a `block` movement after the `in`.
- Original `BLOCK` becomes a manual `RELEASE` of the same lots, and original `RELEASE` a manual `BLOCK` of them.
- Original `TRANSFER` reverses every linked route independently: destination `OUT`, then source `IN`.
- `ADJUSTMENT` reversal is not supported.

Goods brought back take the current expiration date of the lot they left, or its absence, whatever the item's `is_expirable` says today: a date corrected since then holds for them too. A correction made after the reversal does not reach the new lot.

The original transaction metadata is not copied automatically. Reversal metadata belongs to the new reversal transaction and is supplied by the caller. Movement metadata is copied only where the reversal needs the original event context; stock metadata comes from the original inbound lot or the outbound snapshot.

The reversal uses `{$originalTransactionId}:reverse` as its deterministic idempotency key. Repeating the same operation returns the existing reversal. Reusing that key with a different payload fails. A reversal also fails when the stock required for the inverse operation has already been consumed or is otherwise insufficient; goods blocked on a lot count as used, so an `IN` whose lot has blocked goods cannot be reversed until they are released.
