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

A shortage is not a validation error and is not mapped. Out, transfer, and adjustment transactions apply every movement before refusing, then throw one `InsufficientStockException` listing all the movements that lack stock. Its context is `shortages`, a list of `movement` (the index in `movements`), `item_id`, `location_id`, `requested`, `available`, and `unit_code`, with quantities in the movement's unit. A movement short of stock moves nothing, so a later movement of the same item and location sees the stock it would have taken. Previews report the same list.
