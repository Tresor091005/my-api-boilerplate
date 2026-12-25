<?php

declare(strict_types=1);

namespace Lahatre\ImportExport\ViewData;

use Lahatre\ImportExport\Enums\RowOutcome;

final readonly class RowResult
{
    /**
     * @param  list<array{field: string|null, message: string}>  $errors  Why the row is rejected.
     * @param  array{id: string, name: string}|null  $record  The existing record the row updates.
     * @param  list<array{field: string, from: string|bool|null, to: string|bool|null}>  $changes  What the row writes.
     */
    public function __construct(
        public RowOutcome $outcome,
        public array $errors = [],
        public ?array $record = null,
        public array $changes = [],
    ) {}

    /** @return list<string> One by change; it differs as soon as the record, the value replaced or the value written does. */
    public function fingerprints(): array
    {
        return array_map(
            fn (array $change): string => hash('xxh3', serialize([$this->record['id'] ?? null, $change['field'], $change['from'], $change['to']])),
            $this->changes,
        );
    }
}
