<?php

declare(strict_types=1);

namespace Lahatre\Inventory\Exceptions;

use Lahatre\Shared\Exceptions\AssertionException;

/**
 * The movements of a transaction that ask for more than their item holds at their location. A
 * transaction checks all its movements before refusing, so the caller sees every shortage at once.
 *
 * @phpstan-type Shortage array{movement: int|null, item_id: string, location_id: string, requested: string, available: string, unit_code: string}
 */
class InsufficientStockException extends AssertionException
{
    /** @param list<Shortage> $shortages */
    private function __construct(private readonly array $shortages)
    {
        parent::__construct(
            implode(' ', array_map(fn (array $shortage): string => __('inventory::exceptions.insufficient_stock', [
                'item_id'     => $shortage['item_id'],
                'location_id' => $shortage['location_id'],
                'requested'   => $shortage['requested'],
                'available'   => $shortage['available'],
                'unit_code'   => $shortage['unit_code'],
            ]), $shortages)),
            ['shortages' => $shortages],
        );
    }

    /** Quantities are in the movement's unit. */
    public static function forMovement(string $itemId, string $locationId, string $requested, string $available, string $unitCode): self
    {
        return new self([[
            'movement'    => null,
            'item_id'     => $itemId,
            'location_id' => $locationId,
            'requested'   => $requested,
            'available'   => $available,
            'unit_code'   => $unitCode,
        ]]);
    }

    /**
     * The shortages of several movements, each named by its index in the transaction.
     *
     * @param  array<int, self>  $byMovement
     */
    public static function forMovements(array $byMovement): self
    {
        $shortages = [];
        foreach ($byMovement as $index => $exception) {
            foreach ($exception->shortages as $shortage) {
                $shortages[] = ['movement' => $index] + $shortage;
            }
        }

        return new self($shortages);
    }

    /** @return list<Shortage> */
    public function shortages(): array
    {
        return $this->shortages;
    }
}
