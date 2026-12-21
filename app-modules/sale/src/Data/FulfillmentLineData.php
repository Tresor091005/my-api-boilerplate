<?php

declare(strict_types=1);

namespace Lahatre\Sale\Data;

/** What a sale line hands over from a warehouse, in the unit it is sold in; no warehouse for an item that tracks no stock. */
final readonly class FulfillmentLineData
{
    /** @param list<string>|null $stockIds */
    private function __construct(
        public string $saleLineId,
        public ?string $stockLocationId,
        public int $quantity,
        public ?array $stockIds,
    ) {}

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            saleLineId: (string) $data['sale_line_id'],
            stockLocationId: isset($data['stock_location_id']) ? (string) $data['stock_location_id'] : null,
            quantity: (int) $data['quantity'],
            stockIds: isset($data['stock_ids']) ? array_values(array_map(strval(...), (array) $data['stock_ids'])) : null,
        );
    }
}
