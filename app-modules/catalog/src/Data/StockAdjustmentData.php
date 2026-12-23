<?php

declare(strict_types=1);

namespace Lahatre\Catalog\Data;

use Illuminate\Support\Collection;
use Lahatre\Catalog\Enums\StockAdjustmentMode;

final readonly class StockAdjustmentData
{
    /** @param Collection<int, StockAdjustmentLineData> $lines */
    private function __construct(
        public StockAdjustmentMode $mode,
        public string $reason,
        public Collection $lines,
    ) {}

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            mode: StockAdjustmentMode::from((string) $data['mode']),
            reason: (string) $data['reason'],
            lines: collect($data['lines'])->map(StockAdjustmentLineData::fromArray(...))->values(),
        );
    }
}
