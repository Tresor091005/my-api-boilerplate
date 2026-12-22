<?php

declare(strict_types=1);

namespace Lahatre\ImportExport\Data;

/** The converted values of a row. A field that is not mapped, or whose cell is empty, is absent. */
final readonly class ImportRow
{
    /**
     * @param  string|null  $key  Value of the field records are recognized by, in lower case, or the digits of a phone; null when none is.
     * @param  array<string, string|bool>  $values  Dates as `Y-m-d`.
     * @param  list<string>  $defaulted  Fields holding the value chosen for the whole file, not one of the row.
     * @param  bool  $writesDefaults  Whether these values may change the record, or only complete what the row says.
     */
    public function __construct(
        public ?string $key,
        public array $values,
        public array $defaulted = [],
        public bool $writesDefaults = true,
    ) {}

    public function get(string $field): string|bool|null
    {
        return $this->values[$field] ?? null;
    }

    /** Whether the file itself says something of the field on this row. */
    public function hasOwn(string $field): bool
    {
        return isset($this->values[$field]) && !in_array($field, $this->defaulted, true);
    }

    /** @return array<string, string|bool> The values the record must take. */
    public function toWrite(): array
    {
        return $this->writesDefaults ? $this->values : array_diff_key($this->values, array_flip($this->defaulted));
    }

    /** The same row for a record that existed before the file: what was chosen for new ones must not change it. */
    public function keepingKnownValues(): self
    {
        return new self($this->key, $this->values, $this->defaulted, writesDefaults: false);
    }
}
