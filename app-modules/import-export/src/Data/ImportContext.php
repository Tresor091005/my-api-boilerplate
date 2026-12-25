<?php

declare(strict_types=1);

namespace Lahatre\ImportExport\Data;

use Closure;

/** What an importer may need to know of the import beyond the rows it receives. */
final readonly class ImportContext
{
    /**
     * @param  string|null  $matchOn  Field the user recognizes records by, among those of the definition; null creates one per row.
     * @param  bool  $writes  Whether the rows are about to be written, not only checked.
     * @param  Closure(string, string): bool  $holds
     */
    public function __construct(
        public ?string $matchOn,
        public bool $writes,
        private Closure $holds,
    ) {}

    /** Whether any row of the file, even one still to come, gives this value to a unique field. */
    public function fileHolds(string $field, string $value): bool
    {
        return ($this->holds)($field, $value);
    }
}
