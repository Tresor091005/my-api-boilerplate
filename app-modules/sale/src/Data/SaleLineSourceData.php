<?php

declare(strict_types=1);

namespace Lahatre\Sale\Data;

/** A warehouse and its quantity, in the unit the line is sold in; `stockIds` picks lots in that order. */
final readonly class SaleLineSourceData
{
    /** @param list<string>|null $stockIds */
    private function __construct(
        public string $stockLocationId,
        public int $quantity,
        public ?array $stockIds,
    ) {}

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            stockLocationId: (string) $data['stock_location_id'],
            quantity: (int) $data['quantity'],
            stockIds: isset($data['stock_ids']) ? array_values(array_map(strval(...), (array) $data['stock_ids'])) : null,
        );
    }
}
