<?php

declare(strict_types=1);

namespace Lahatre\Sale\Data;

use Illuminate\Support\Collection;

final readonly class SaleLineData
{
    /**
     * @param  Collection<int, SaleLineSourceData>  $sources
     * @param  Collection<int, SaleLineSourceData>  $preferredSources
     */
    private function __construct(
        public string $catalogItemId,
        public string $unitCode,
        public int $quantity,
        public string $priceLevelId,
        public string $unitAmount,
        public Collection $sources,
        public Collection $preferredSources,
    ) {}

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            catalogItemId: (string) $data['catalog_item_id'],
            unitCode: (string) $data['unit_code'],
            quantity: (int) $data['quantity'],
            priceLevelId: (string) $data['price_level_id'],
            unitAmount: (string) $data['unit_amount'],
            sources: self::sources($data['sources'] ?? []),
            preferredSources: self::sources($data['preferred_sources'] ?? []),
        );
    }

    /**
     * @param  array<int, array<string, mixed>>  $sources
     * @return Collection<int, SaleLineSourceData>
     */
    private static function sources(array $sources): Collection
    {
        return collect($sources)
            ->map(fn (array $source): SaleLineSourceData => SaleLineSourceData::fromArray($source))
            ->values();
    }
}
