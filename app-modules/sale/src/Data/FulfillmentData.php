<?php

declare(strict_types=1);

namespace Lahatre\Sale\Data;

use Illuminate\Support\Collection;

final readonly class FulfillmentData
{
    /** @param Collection<int, FulfillmentLineData> $lines */
    private function __construct(
        public Collection $lines,
    ) {}

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            lines: collect($data['lines'] ?? [])
                ->map(fn (array $line): FulfillmentLineData => FulfillmentLineData::fromArray($line))
                ->values(),
        );
    }
}
