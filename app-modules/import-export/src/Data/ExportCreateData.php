<?php

declare(strict_types=1);

namespace Lahatre\ImportExport\Data;

use Lahatre\ImportExport\Enums\Delimiter;
use Lahatre\ImportExport\Enums\FileFormat;

final readonly class ExportCreateData
{
    /**
     * @param  list<string>|null  $columns  Null for every column.
     * @param  array<string, mixed>  $filters
     */
    private function __construct(
        public string $dataset,
        public FileFormat $format,
        public ?Delimiter $delimiter,
        public ?array $columns,
        public array $filters,
    ) {}

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        $format = FileFormat::from($data['format']);

        return new self(
            dataset: $data['dataset'],
            format: $format,
            delimiter: $format === FileFormat::Csv ? Delimiter::from($data['delimiter'] ?? Delimiter::Semicolon->value) : null,
            columns: $data['columns'] ?? null,
            filters: $data['filters'] ?? [],
        );
    }
}
