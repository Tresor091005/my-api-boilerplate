# Validation error mapping

Transaction validation uses package payload keys by default. An integration may provide `errorKeyMap` when its request shape uses different business keys.

```php
$inventory->recordTransaction(
    data: $payload,
    errorKeyMap: [
        'movements.*.item_id' => 'lines.*.product_id',
        'movements.*.location_id' => 'locations.*.id',
    ],
);
```

The same option is available on transaction previews, reversals, and reversal previews. Wildcards are replaced in order and the number of wildcards must remain compatible. A mapping for `movements.*.stock_ids` can cover descendant keys such as `movements.0.stock_ids.2` when the caller does not expose the internal stock index.

## Stock shortages

A shortage is not a validation error and is not mapped. Out, transfer, and adjustment transactions apply every movement before refusing, then throw one `InsufficientStockException` listing all the movements that lack stock. Its context is `shortages`, a list of `movement` (the index in `movements`), `item_id`, `location_id`, `requested`, `available`, `unit_code`, and `blocked`, with quantities in the movement's unit. `blocked` is true for a release or a `is_from_blocked` deduction, whose `available` is what the transaction's reference has blocked. Block transactions report shortages the same way. A movement short of stock moves nothing, so a later movement of the same item and location sees the stock it would have taken. Previews report the same list.

## Adjustments of a stock that changed

An adjustment whose `expected_quantity` is no longer what is on hand throws `AdjustmentStockChangedException`. Its context holds `item_id`, `location_id`, `expected`, `on_hand`, and `unit_code`, with quantities in the movement's unit.

## Adjustments below blocked goods

An adjustment whose target is below the blocked quantity of its item and location throws `AdjustmentBelowBlockedException`. Its context holds `item_id`, `location_id`, `counted`, `blocked`, `unit_code`, and `blocks`, the references holding the goods with their `reference_type`, `reference_id`, and `quantity`, in the movement's unit.

