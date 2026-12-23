<?php

declare(strict_types=1);

return [
    'organization_resolution_failed'      => 'Unable to resolve the organization for this inventory operation.',
    'organization_mismatch'               => 'The referenced model does not belong to the current organization.',
    'idempotency_key_reused'              => 'The idempotency key has already been used with a different transaction payload.',
    'adjustment_no_op'                    => 'The target quantity is already the current stock. Item :item_id, location :location_id.',
    'adjustment_currency_required'        => 'A currency code is required to calculate the average cost for item :item_id at location :location_id.',
    'adjustment_average_cost_unavailable' => 'No stock on hand in currency :currency_code gives an average cost for item :item_id at location :location_id. Give the total cost of the goods that enter.',
    'inbound_cost_required'               => 'A total cost is required when creating inbound stock for item :item_id at location :location_id.',
    'base_unit_not_found'                 => 'System integrity error: base unit :base_unit_code for item :item_id could not be resolved.',
    'base_unit_ratio_integrity'           => 'System integrity error: base unit :base_unit_code for item :item_id must have a ratio of 1.',
    'insufficient_stock'                  => 'Insufficient stock for item :item_id at location :location_id. Requested: :requested :unit_code, Available: :available :unit_code.',
    'insufficient_blocked_stock'          => 'Insufficient blocked stock for item :item_id at location :location_id. Requested: :requested :unit_code, Blocked by this reference: :available :unit_code.',
    'adjustment_stock_changed'            => 'The stock of item :item_id at location :location_id is no longer the one expected. Expected: :expected :unit_code, On hand: :on_hand :unit_code. Read it and adjust it again.',
    'adjustment_below_blocked'            => 'The counted quantity of item :item_id at location :location_id is below its blocked stock. Counted: :counted :unit_code, Blocked: :blocked :unit_code. Release the blocked stock first.',
    'transfer'                            => [
        'balance_mismatch'      => 'Transfer balance mismatch for item :item_id. Total IN: :in :base_unit, Total OUT: :out :base_unit.',
        'imbalance_destination' => 'Transfer imbalance detected for item :item: Destination location :location could not be fully filled from source stocks.',
        'imbalance_source'      => 'Transfer imbalance detected for item :item: Source stocks were not fully distributed to destinations.',
    ],
    'unit_group_mismatch'                      => 'Unit group mismatch for item :item_code: provided unit :provided_unit_code belongs to a different group than base unit :base_unit_code.',
    'transaction_not_found'                    => 'The inventory transaction could not be found in the current organization.',
    'item_has_active_stock'                    => 'Inventory tracking cannot be disabled while item :item_id has active stock.',
    'item_cannot_delete_with_active_stock'     => 'The inventory item :item_id cannot be deleted while active stock remains.',
    'location_cannot_delete_with_active_stock' => 'The inventory location :location_id cannot be deleted while active stock remains.',
    'transaction_already_reversed'             => 'The inventory transaction has already been reversed.',
    'reversal_cannot_be_reversed'              => 'A reversal transaction cannot itself be reversed.',
    'reversal_type_not_supported'              => 'Only IN, OUT, BLOCK, RELEASE and unambiguous TRANSFER transactions can be reversed.',
    'reversal_item_tracking_disabled'          => 'The inventory transaction cannot be reversed because item :item_id has stock tracking disabled.',
    'reversal_inconsistency'                   => 'The inventory transaction cannot be reversed because its persisted data is inconsistent.',
    'reversal_stock_already_used'              => 'The inventory transaction cannot be reversed because stock lot :stock_id from movement :movement_id has already been used. Required: :requested, remaining: :remaining.',
];
