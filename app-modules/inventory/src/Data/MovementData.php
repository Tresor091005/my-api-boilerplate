<?php

declare(strict_types=1);

namespace Lahatre\Inventory\Data;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Lahatre\Inventory\Enums\DeductionStrategy;
use Lahatre\Inventory\Enums\MovementType;
use Lahatre\Master\Contracts\MasterInterface;

final readonly class MovementData
{
    /**
     * @param  array<int, string>|null  $stockIds
     * @param  array<string, mixed>|null  $metadata
     * @param  array<string, mixed>|null  $stockMetadata
     * @param  array<array-key, array<string, mixed>>|null  $costBreakdown
     * @param  array<string, int>  $leaveBlocked  in base units, keyed by stock id
     */
    private function __construct(
        public string $itemId,
        public string $locationId,
        public ?string $toLocationId,
        public ?MovementType $type,
        public string $quantity,
        public string $unitCode,
        public ?int $totalCost,
        public ?string $currencyCode,
        public ?CarbonImmutable $expirationDate,
        public ?DeductionStrategy $strategy,
        public ?array $stockIds,
        public ?array $metadata,
        public ?array $stockMetadata,
        public ?array $exchangeMetadata,
        public bool $isFromBlocked = false,
        public bool $expirationUnknown = false,
        public ?array $costBreakdown = null,
        public ?string $expectedQuantity = null,
        public array $leaveBlocked = [],
    ) {}

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data, MasterInterface $masterInterface, bool $costsInMinor = false): self
    {
        $type = $data['type'] ?? null;
        $strategy = $data['strategy'] ?? null;
        $expirationDate = $data['expiration_date'] ?? null;

        return new self(
            itemId: $data['item_id'],
            locationId: $data['location_id'],
            toLocationId: $data['to_location_id'] ?? null,
            type: is_string($type) ? MovementType::from($type) : $type,
            quantity: (string) $data['quantity'],
            unitCode: $data['unit_code'],
            totalCost: isset($data['total_cost'], $data['currency_code'])
                ? ($costsInMinor
                    ? (int) $data['total_cost']
                    : (int) $masterInterface->toMinor((string) $data['total_cost'], $data['currency_code']))
                : ($data['total_cost'] ?? null),
            currencyCode: $data['currency_code'] ?? null,
            expirationDate: $expirationDate instanceof DateTimeInterface
                ? CarbonImmutable::instance($expirationDate)->startOfDay()
                : ($expirationDate !== null
                    ? CarbonImmutable::createFromFormat('!Y-m-d', (string) $expirationDate)
                    : null),
            strategy: is_string($strategy) ? DeductionStrategy::from($strategy) : $strategy,
            stockIds: $data['stock_ids'] ?? null,
            metadata: $data['metadata'] ?? null,
            stockMetadata: $data['stock_metadata'] ?? null,
            exchangeMetadata: $data['exchange_metadata'] ?? null,
            isFromBlocked: (bool) ($data['is_from_blocked'] ?? false),
            expirationUnknown: (bool) ($data['expiration_unknown'] ?? false),
            costBreakdown: $data['cost_breakdown'] ?? null,
            expectedQuantity: isset($data['expected_quantity']) ? (string) $data['expected_quantity'] : null,
            leaveBlocked: array_map(intval(...), $data['leave_blocked'] ?? []),
        );
    }

    /**
     * @param  array<string, mixed>  $exchangeMetadata
     * @param  array<array-key, array<string, mixed>>|null  $costBreakdown
     */
    public function withConvertedCost(
        int $totalCost,
        string $currencyCode,
        array $exchangeMetadata,
        ?array $costBreakdown,
    ): self {
        return new self(
            itemId: $this->itemId,
            locationId: $this->locationId,
            toLocationId: $this->toLocationId,
            type: $this->type,
            quantity: $this->quantity,
            unitCode: $this->unitCode,
            totalCost: $totalCost,
            currencyCode: $currencyCode,
            expirationDate: $this->expirationDate,
            strategy: $this->strategy,
            stockIds: $this->stockIds,
            metadata: $this->metadata,
            stockMetadata: $this->stockMetadata,
            exchangeMetadata: $exchangeMetadata,
            isFromBlocked: $this->isFromBlocked,
            expirationUnknown: $this->expirationUnknown,
            costBreakdown: $costBreakdown,
            expectedQuantity: $this->expectedQuantity,
            leaveBlocked: $this->leaveBlocked,
        );
    }
}
