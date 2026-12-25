<?php

declare(strict_types=1);

namespace Lahatre\Sale\Services;

use Lahatre\Inventory\Models\InventoryMovement;
use Lahatre\Sale\Data\ReturnOrigin;
use Lahatre\Sale\Models\FulfillmentLine;
use Lahatre\Sale\Models\SaleReturnLine;
use Lahatre\Shared\Support\ProportionalSplit;

/**
 * What the customer still has of the goods delivered, lot by lot, the latest first. Return lines
 * take from it one after the other, each piece with its exact share of the cost of its lot.
 *
 * @phpstan-type DeliveredLot array{fulfillment_line: FulfillmentLine, movement: InventoryMovement|null, quantity: int, parts: array<array-key, array<string, mixed>>}
 */
final class DeliveredGoods
{
    /** @param list<DeliveredLot> $lots no movement for goods that left no stock */
    public function __construct(private array $lots) {}

    /** @return list<ReturnOrigin>|null null when fewer are left than the line takes back */
    public function take(SaleReturnLine $line): ?array
    {
        $left = $line->quantity;
        $origins = [];

        foreach ($this->lots as $index => $lot) {
            $quantity = min($left, $lot['quantity']);
            if ($quantity === 0 || !$this->isFrom($line, $lot)) {
                continue;
            }

            $parts = ProportionalSplit::pieces($lot['parts'], held: $lot['quantity'], taken: 0, taking: $quantity);
            $origins[] = new ReturnOrigin($line, $lot['fulfillment_line'], $lot['movement'], $quantity, $parts);
            $this->lots[$index]['quantity'] -= $quantity;
            $this->lots[$index]['parts'] = ProportionalSplit::without($lot['parts'], $parts);
            $left -= $quantity;
        }

        return $left === 0 ? $origins : null;
    }

    /** @param DeliveredLot $lot */
    private function isFrom(SaleReturnLine $line, array $lot): bool
    {
        return $lot['fulfillment_line']->sale_line_id === $line->sale_line_id
            && in_array($line->fulfillment_id, [null, $lot['fulfillment_line']->fulfillment_id], true)
            && in_array($line->stock_id, [null, $lot['movement']?->stock_id], true);
    }
}
