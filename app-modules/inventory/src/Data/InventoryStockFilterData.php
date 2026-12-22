<?php

declare(strict_types=1);

namespace Lahatre\Inventory\Data;

use Carbon\CarbonImmutable;

final readonly class InventoryStockFilterData
{
    /**
     * @param  array<int, string>|null  $itemId
     * @param  array<int, string>|null  $locationId
     */
    private function __construct(
        public int $perPage,
        public ?string $cursor,
        public ?array $itemId,
        public ?array $locationId,
        public ?CarbonImmutable $expiringBefore,
        public ?bool $expirationUnknown,
        public ?bool $hasRemaining,
        public ?bool $hasOnHand,
        public string $sortBy,
    ) {}

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            perPage: (int) ($data['per_page'] ?? 50),
            cursor: $data['cursor'] ?? null,
            itemId: $data['item_id'] ?? null,
            locationId: $data['location_id'] ?? null,
            expiringBefore: isset($data['expiring_before'])
                ? CarbonImmutable::createFromFormat('!Y-m-d', $data['expiring_before'])
                : (isset($data['expiring_within_days'])
                    ? CarbonImmutable::today()->addDays((int) $data['expiring_within_days'])
                    : null),
            expirationUnknown: isset($data['expiration_unknown']) ? filter_var($data['expiration_unknown'], FILTER_VALIDATE_BOOLEAN) : null,
            hasRemaining: isset($data['has_remaining']) ? filter_var($data['has_remaining'], FILTER_VALIDATE_BOOLEAN) : null,
            hasOnHand: isset($data['has_on_hand']) ? filter_var($data['has_on_hand'], FILTER_VALIDATE_BOOLEAN) : null,
            sortBy: $data['sort_by'] ?? 'id',
        );
    }
}
