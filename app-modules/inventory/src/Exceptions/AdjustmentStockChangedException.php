<?php

declare(strict_types=1);

namespace Lahatre\Inventory\Exceptions;

use Lahatre\Shared\Exceptions\AssertionException;

final class AdjustmentStockChangedException extends AssertionException
{
    /** @param array<string, mixed> $context */
    private function __construct(string $message, array $context)
    {
        parent::__construct($message, $context);
    }

    /** Quantities are in the movement's unit. */
    public static function forMovement(string $itemId, string $locationId, string $expected, string $onHand, string $unitCode): self
    {
        $context = [
            'item_id'     => $itemId,
            'location_id' => $locationId,
            'expected'    => $expected,
            'on_hand'     => $onHand,
            'unit_code'   => $unitCode,
        ];

        return new self(__('inventory::exceptions.adjustment_stock_changed', $context), $context);
    }
}
