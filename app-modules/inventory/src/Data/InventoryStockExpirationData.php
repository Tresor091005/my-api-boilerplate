<?php

declare(strict_types=1);

namespace Lahatre\Inventory\Data;

use Carbon\CarbonImmutable;

final readonly class InventoryStockExpirationData
{
    private function __construct(
        public ?CarbonImmutable $expirationDate,
        public bool $expirationUnknown,
    ) {}

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            expirationDate: isset($data['expiration_date'])
                ? CarbonImmutable::createFromFormat('!Y-m-d', $data['expiration_date'])
                : null,
            expirationUnknown: (bool) ($data['expiration_unknown'] ?? false),
        );
    }
}
