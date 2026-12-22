<?php

declare(strict_types=1);

namespace Lahatre\ImportExport\Support;

use Closure;
use Illuminate\Support\Str;
use Lahatre\ImportExport\Data\ImportDefinition;
use Lahatre\ImportExport\Data\ImportRow;
use Lahatre\ImportExport\Data\LayoutData;
use Lahatre\ImportExport\Enums\FieldType;
use Lahatre\ImportExport\Models\Import;

/** Turns the raw cells of a row into the values of its fields, as the user mapped them. */
final readonly class RowReader
{
    /** Beyond, a cell holds more than one phone number. */
    private const int LONGEST_PHONE = 15;

    private CellConverter $converter;

    /** @var array<string, array{columns?: list<int>, value?: string, words?: array{yes: list<string>, no: list<string>}}> */
    private array $mapping;

    private ?string $matchOn;

    /** @var array<string, RepeatedKeys> By field that two rows must not share. */
    private array $repeatedKeys;

    public function __construct(private ImportDefinition $definition, Import $import)
    {
        $this->converter = new CellConverter($import->format, $import->date_order, LayoutData::fromArray($import->layout)->countsDaysFrom1904);
        $this->mapping = $import->mapping;
        $this->matchOn = $import->match_on;
        $repeatedKeys = [];

        foreach (array_intersect_key($definition->fields, $this->mapping) as $name => $field) {
            if ($field->isUnique || $name === $this->matchOn) {
                $repeatedKeys[$name] = new RepeatedKeys;
            }
        }

        $this->repeatedKeys = $repeatedKeys;
    }

    /** @return list<int> Columns the mapping reads, counted from 1. */
    public function positions(): array
    {
        return $this->columnsOf($this->mapping);
    }

    /** @return list<int> Columns of the fields that two rows must not share. */
    public function keyPositions(): array
    {
        return $this->columnsOf(array_intersect_key($this->mapping, $this->repeatedKeys));
    }

    /**
     * Every row of the file must pass here before any is read.
     *
     * @param  array<int, array<int, string|null>>  $rows  Cells by position, by row number.
     */
    public function noteKeys(array $rows): void
    {
        foreach ($rows as $cells) {
            foreach ($this->repeatedKeys as $name => $repeatedKeys) {
                $value = $this->value($name, $this->texts($name, $cells), fn (string $message): null => null);

                if ($value !== null) {
                    $repeatedKeys->note($this->key($name, (string) $value));
                }
            }
        }
    }

    /** Whether a row of the file gives this value to a field that two rows must not share. */
    public function holds(string $field, string $value): bool
    {
        return isset($this->repeatedKeys[$field]) && $this->repeatedKeys[$field]->holds($this->key($field, $value));
    }

    /**
     * @param  array<int, string|null>  $cells
     * @return array{ImportRow|null, list<array{field: string|null, message: string}>} No row when nothing tells which record it is about.
     */
    public function read(array $cells): array
    {
        $values = [];
        $defaulted = [];
        $errors = [];

        foreach (array_keys($this->mapping) as $name) {
            $texts = $this->texts($name, $cells);
            $value = $this->value($name, $texts, function (string $message) use (&$errors, $name): void {
                $errors[] = ['field' => $name, 'message' => $message];
            });

            if ($value === null) {
                continue;
            }

            $values[$name] = $value;

            if ($texts === []) {
                $defaulted[] = $name;
            }
        }

        foreach ($this->repeatedKeys as $name => $repeatedKeys) {
            if (isset($values[$name]) && $repeatedKeys->isRepeated($this->key($name, (string) $values[$name]))) {
                $errors[] = ['field' => $name, 'message' => __('import-export::validation.row.key_repeated', ['field' => $this->definition->fields[$name]->label])];
            }
        }

        if ($this->matchOn === null) {
            return [new ImportRow(null, $values, $defaulted), $errors];
        }

        $refused = in_array($this->matchOn, array_column($errors, 'field'), true);

        if (!$refused && !isset($values[$this->matchOn])) {
            $errors[] = $this->matchError(__('import-export::validation.row.key_missing', ['field' => $this->definition->fields[$this->matchOn]->label]));
            $refused = true;
        }

        $key = $refused ? null : $this->key($this->matchOn, (string) $values[$this->matchOn]);

        if ($key !== null && $this->definition->fields[$this->matchOn]->type === FieldType::Phone && strlen($key) > self::LONGEST_PHONE) {
            $errors[] = $this->matchError(__('import-export::validation.row.several_phones'));
            $key = null;
        }

        return [$key === null ? null : new ImportRow($key, $values, $defaulted), $errors];
    }

    /**
     * @param  list<string>  $texts
     * @param  Closure(string): void  $fail
     */
    private function value(string $name, array $texts, Closure $fail): string|bool|null
    {
        $source = $this->mapping[$name];

        if ($texts === []) {
            $default = CellConverter::clean($source['value'] ?? null);
            $texts = $default === null ? [] : [$default];
        }

        return $texts === [] ? null : $this->converter->convert($this->definition->fields[$name], $texts, $source['words'] ?? [], $fail);
    }

    /**
     * @param  array<int, string|null>  $cells
     * @return list<string> What the columns of the field hold, without the empty ones.
     */
    private function texts(string $name, array $cells): array
    {
        $texts = [];

        foreach ($this->mapping[$name]['columns'] ?? [] as $position) {
            $text = CellConverter::clean($cells[$position]);

            if ($text !== null) {
                $texts[] = $text;
            }
        }

        return $texts;
    }

    private function key(string $name, string $value): string
    {
        return $this->definition->fields[$name]->type === FieldType::Phone ? Str::numbers($value) : Str::lower($value);
    }

    /** @return array{field: string|null, message: string} */
    private function matchError(string $message): array
    {
        return ['field' => $this->matchOn, 'message' => $message];
    }

    /**
     * @param  array<string, array{columns?: list<int>, value?: string, words?: array{yes: list<string>, no: list<string>}}>  $mapping
     * @return list<int>
     */
    private function columnsOf(array $mapping): array
    {
        return array_values(array_unique(array_merge(...array_values(array_map(fn (array $source): array => $source['columns'] ?? [], $mapping)))));
    }
}
