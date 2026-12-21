<?php

declare(strict_types=1);

namespace Lahatre\Sale\Data;

use Illuminate\Support\Collection;

/** The new sources of some lines of a sale, each line's replacing all it had. */
final readonly class SaleSourcesData
{
    /** @param Collection<string, Collection<int, SaleLineSourceData>> $sources keyed by line id */
    private function __construct(
        public Collection $sources,
    ) {}

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            sources: collect($data['lines'] ?? [])->mapWithKeys(fn (array $line): array => [
                (string) $line['sale_line_id'] => collect($line['sources'] ?? [])
                    ->map(fn (array $source): SaleLineSourceData => SaleLineSourceData::fromArray($source))
                    ->values(),
            ]),
        );
    }
}
