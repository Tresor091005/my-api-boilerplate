<?php

declare(strict_types=1);

namespace Lahatre\Sale\Data;

final readonly class FulfillmentLossData
{
    /**
     * @param  string|null  $stockId  the lot the goods lost came from, when it is known
     * @param  int  $quantity  in the unit the line is sold in
     */
    private function __construct(
        public string $fulfillmentLineId,
        public ?string $stockId,
        public int $quantity,
    ) {}

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            fulfillmentLineId: (string) $data['fulfillment_line_id'],
            stockId: isset($data['stock_id']) ? (string) $data['stock_id'] : null,
            quantity: (int) $data['quantity'],
        );
    }
}
