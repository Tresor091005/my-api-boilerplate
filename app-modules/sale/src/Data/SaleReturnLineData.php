<?php

declare(strict_types=1);

namespace Lahatre\Sale\Data;

/** What comes back of a sale line to a warehouse, in the unit it is sold in; no warehouse for an item that tracks no stock. */
final readonly class SaleReturnLineData
{
    /**
     * @param  string|null  $fulfillmentId  the delivery the goods came from, when known
     * @param  string|null  $stockId  the lot of that delivery they came from, when known
     */
    private function __construct(
        public string $saleLineId,
        public ?string $stockLocationId,
        public int $quantity,
        public ?string $fulfillmentId,
        public ?string $stockId,
    ) {}

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            saleLineId: (string) $data['sale_line_id'],
            stockLocationId: isset($data['stock_location_id']) ? (string) $data['stock_location_id'] : null,
            quantity: (int) $data['quantity'],
            fulfillmentId: isset($data['fulfillment_id']) ? (string) $data['fulfillment_id'] : null,
            stockId: isset($data['stock_id']) ? (string) $data['stock_id'] : null,
        );
    }
}
