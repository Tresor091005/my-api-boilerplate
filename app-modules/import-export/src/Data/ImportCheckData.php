<?php

declare(strict_types=1);

namespace Lahatre\ImportExport\Data;

use Illuminate\Support\Str;
use Lahatre\ImportExport\Enums\DateOrder;
use Lahatre\ImportExport\Enums\ImportMode;
use Lahatre\ImportExport\Support\CellConverter;

final readonly class ImportCheckData
{
    /**
     * @param  array<string, array{columns?: list<int>, value?: string, words?: array{yes: list<string>, no: list<string>}}>  $mapping
     * @param  string|null  $matchOn  Field records are recognized by; null creates one per row.
     */
    private function __construct(
        public array $mapping,
        public ?string $matchOn,
        public ImportMode $mode,
        public DateOrder $dateOrder,
    ) {}

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            mapping: array_map(self::source(...), $data['mapping']),
            matchOn: $data['match_on'],
            mode: ImportMode::from($data['mode']),
            dateOrder: DateOrder::from($data['date_order'] ?? DateOrder::DayFirst->value),
        );
    }

    /**
     * @param  array<string, mixed>  $source
     * @return array{columns?: list<int>, value?: string, words?: array{yes: list<string>, no: list<string>}}
     */
    private static function source(array $source): array
    {
        return [
            ...isset($source['columns']) ? ['columns' => array_map(intval(...), array_values($source['columns']))] : [],
            ...isset($source['value']) ? ['value' => (string) $source['value']] : [],
            ...isset($source['words']) ? ['words' => ['yes' => self::words($source['words']['yes'] ?? []), 'no' => self::words($source['words']['no'] ?? [])]] : [],
        ];
    }

    /**
     * @param  list<string>  $words
     * @return list<string>
     */
    private static function words(array $words): array
    {
        return array_values(array_unique(array_map(fn (string $word): string => Str::lower((string) CellConverter::clean($word)), $words)));
    }
}
