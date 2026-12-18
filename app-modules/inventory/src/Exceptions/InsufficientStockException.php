<?php

declare(strict_types=1);

namespace Lahatre\Inventory\Exceptions;

use Lahatre\Shared\Exceptions\AssertionException;

/**
 * The movements of a transaction that ask for more than their item holds at their location, or, for
 * a movement on blocked stock (`blocked` true), more than the transaction's reference has blocked
 * there. A transaction checks all its movements before refusing, so the caller sees every shortage
 * at once.
 *
 * @phpstan-type Shortage array{movement: int|null, item_id: string, location_id: string, requested: string, available: string, unit_code: string, blocked: bool}
 */
class InsufficientStockException extends AssertionException
{
    /** @param list<Shortage> $shortages */
    private function __construct(private readonly array $shortages)
    {
        parent::__construct(
            implode(' ', array_map(fn (array $shortage): string => __($shortage['blocked'] ? 'inventory::exceptions.insufficient_blocked_stock' : 'inventory::exceptions.insufficient_stock', [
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
        return new self([self::shortage($itemId, $locationId, $requested, $available, $unitCode, blocked: false)]);
    }

    /** A movement on blocked stock asking for more than its reference has blocked; quantities are in the movement's unit. */
    public static function forBlockedMovement(string $itemId, string $locationId, string $requested, string $available, string $unitCode): self
    {
        return new self([self::shortage($itemId, $locationId, $requested, $available, $unitCode, blocked: true)]);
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

    /** @return Shortage */
    private static function shortage(string $itemId, string $locationId, string $requested, string $available, string $unitCode, bool $blocked): array
    {
        return [
            'movement'    => null,
            'item_id'     => $itemId,
            'location_id' => $locationId,
            'requested'   => $requested,
            'available'   => $available,
            'unit_code'   => $unitCode,
            'blocked'     => $blocked,
        ];
    }

    /** @return list<Shortage> */
    public function shortages(): array
    {
        return $this->shortages;
    }
}
