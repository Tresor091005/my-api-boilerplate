<?php

declare(strict_types=1);

namespace Lahatre\Sale\Data;

use Lahatre\Inventory\Models\InventoryMovement;
use Lahatre\Inventory\Services\CostBreakdown;
use Lahatre\Sale\Models\FulfillmentLine;
use Lahatre\Sale\Models\SaleReturnLine;

/** What a return line takes back of one delivery and one lot. */
final readonly class ReturnOrigin
{
    /**
     * @param  InventoryMovement|null  $movement  what took the lot out; none when no stock moved
     * @param  int  $quantity  in the sale line's base unit
     * @param  array<array-key, array<string, mixed>>  $costBreakdown  the piece of the movement's breakdown that comes back
     */
    public function __construct(
        public SaleReturnLine $line,
        public FulfillmentLine $fulfillmentLine,
        public ?InventoryMovement $movement,
        public int $quantity,
        public array $costBreakdown,
    ) {}

    /** In minor units; null when no stock moved. */
    public function totalCost(): ?int
    {
        return $this->movement === null ? null : CostBreakdown::cost($this->costBreakdown);
    }
}
