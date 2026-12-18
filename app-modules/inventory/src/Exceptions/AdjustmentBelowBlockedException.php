<?php

declare(strict_types=1);

namespace Lahatre\Inventory\Exceptions;

use Lahatre\Shared\Exceptions\AssertionException;

/**
 * An adjustment counting fewer goods than are blocked: blocked goods belong to their references,
 * so the count is refused until those references release them.
 *
 * @phpstan-type Block array{reference_type: string, reference_id: string, quantity: string}
 */
final class AdjustmentBelowBlockedException extends AssertionException
{
    /** @param array<string, mixed> $context */
    private function __construct(string $message, array $context)
    {
        parent::__construct($message, $context);
    }

    /**
     * Quantities are in the movement's unit.
     *
     * @param  list<Block>  $blocks
     */
    public static function forMovement(string $itemId, string $locationId, string $counted, string $blocked, string $unitCode, array $blocks): self
    {
        return new self(
            __('inventory::exceptions.adjustment_below_blocked', [
                'item_id'     => $itemId,
                'location_id' => $locationId,
                'counted'     => $counted,
                'blocked'     => $blocked,
                'unit_code'   => $unitCode,
            ]),
            [
                'item_id'     => $itemId,
                'location_id' => $locationId,
                'counted'     => $counted,
                'blocked'     => $blocked,
                'unit_code'   => $unitCode,
                'blocks'      => $blocks,
            ],
        );
    }
}
