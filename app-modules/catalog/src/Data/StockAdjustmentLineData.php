<?php

declare(strict_types=1);

namespace Lahatre\Catalog\Data;

final readonly class StockAdjustmentLineData
{
    /**
     * @param  int  $quantity  what there is, or the difference, by the mode of the adjustment
     * @param  string|null  $expectedQuantity  what the user was shown when counting
     * @param  list<string>  $stockIds  the lots the goods leave from, read only when they leave
     * @param  string|null  $expirationDate  of the goods that enter, as $expirationUnknown
     * @param  string|null  $totalCost  of the goods that enter where there were none
     */
    private function __construct(
        public string $stockLocationId,
        public string $catalogItemId,
        public int $quantity,
        public string $unitCode,
        public ?string $expectedQuantity,
        public array $stockIds,
        public ?string $expirationDate,
        public bool $expirationUnknown,
        public ?string $totalCost,
    ) {}

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            stockLocationId: (string) $data['stock_location_id'],
            catalogItemId: (string) $data['catalog_item_id'],
            quantity: (int) $data['quantity'],
            unitCode: (string) $data['unit_code'],
            expectedQuantity: isset($data['expected_quantity']) ? (string) $data['expected_quantity'] : null,
            stockIds: array_values($data['stock_ids'] ?? []),
            expirationDate: $data['expiration_date'] ?? null,
            expirationUnknown: (bool) ($data['expiration_unknown'] ?? false),
            totalCost: isset($data['total_cost']) ? (string) $data['total_cost'] : null,
        );
    }
}
