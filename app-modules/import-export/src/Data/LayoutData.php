<?php

declare(strict_types=1);

namespace Lahatre\ImportExport\Data;

use Lahatre\ImportExport\Enums\Delimiter;

/** Where the table is in a file. What is null is found by the inspection. */
final readonly class LayoutData
{
    private function __construct(
        public ?string $sheet,
        public ?int $headerRow,
        public ?Delimiter $delimiter,
        public bool $countsDaysFrom1904,
    ) {}

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        $delimiter = $data['delimiter'] ?? null;

        return new self(
            sheet: $data['sheet'] ?? null,
            headerRow: isset($data['header_row']) ? (int) $data['header_row'] : null,
            delimiter: is_string($delimiter) ? Delimiter::from($delimiter) : null,
            countsDaysFrom1904: (bool) ($data['days_from_1904'] ?? false),
        );
    }

    /** @return array{sheet: string|null, header_row: int|null, delimiter: string|null, days_from_1904: bool} */
    public function toArray(): array
    {
        return [
            'sheet'          => $this->sheet,
            'header_row'     => $this->headerRow,
            'delimiter'      => $this->delimiter?->value,
            'days_from_1904' => $this->countsDaysFrom1904,
        ];
    }
}
