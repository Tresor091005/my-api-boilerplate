<?php

declare(strict_types=1);

namespace Lahatre\Sale\Data;

use Illuminate\Support\Collection;

final readonly class SaleReturnData
{
    /** @param Collection<int, SaleReturnLineData> $lines */
    private function __construct(
        public string $reason,
        public Collection $lines,
    ) {}

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            reason: (string) $data['reason'],
            lines: collect($data['lines'])->values()->map(SaleReturnLineData::fromArray(...)),
        );
    }
}
