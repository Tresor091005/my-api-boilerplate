<?php

declare(strict_types=1);

namespace Lahatre\ImportExport\Data;

final readonly class ImportFilterData
{
    private function __construct(
        public int $perPage,
        public ?string $cursor,
        public string $sortBy,
        public string $sortOrder,
        public ?string $dataset,
        public ?string $status,
    ) {}

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            perPage: (int) ($data['per_page'] ?? 15),
            cursor: $data['cursor'] ?? null,
            sortBy: 'created_at',
            sortOrder: $data['sort_order'] ?? 'desc',
            dataset: $data['dataset'] ?? null,
            status: $data['status'] ?? null,
        );
    }
}
