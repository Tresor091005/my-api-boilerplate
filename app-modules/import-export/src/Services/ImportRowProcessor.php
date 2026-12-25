<?php

declare(strict_types=1);

namespace Lahatre\ImportExport\Services;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Lahatre\ImportExport\Contracts\ImporterInterface;
use Lahatre\ImportExport\Data\ImportContext;
use Lahatre\ImportExport\Data\ImportDefinition;
use Lahatre\ImportExport\Data\ImportRow;
use Lahatre\ImportExport\Enums\ImportMode;
use Lahatre\ImportExport\Enums\RowOutcome;
use Lahatre\ImportExport\Models\Import;
use Lahatre\ImportExport\Support\RowReader;
use Lahatre\ImportExport\ViewData\RowResult;
use Lahatre\Shared\Exceptions\AssertionException;

/** Takes the raw rows of one import to their outcome. Checking and importing differ only by the writes. */
final readonly class ImportRowProcessor
{
    private ImportDefinition $definition;

    private ImportMode $mode;

    private ?string $matchOn;

    private ImportContext $context;

    /** @var array<string, string> */
    private array $labels;

    public function __construct(
        private ImporterInterface $importer,
        private RowReader $reader,
        Import $import,
        private bool $writes,
    ) {
        $this->definition = $importer->definition();
        $this->mode = $import->mode;
        $this->matchOn = $import->match_on;
        $this->context = new ImportContext($import->match_on, $writes, $reader->holds(...));
        $this->labels = $this->definition->labels();
    }

    /**
     * @param  array<int, array<int, string|null>>  $rows  Cells by position, by row number.
     * @param  array<int, list<string>>  $expected  By row number, the fingerprints of the changes the check announced.
     * @return array<int, RowResult> By row number.
     */
    public function process(array $rows, array $expected = []): array
    {
        $results = [];
        $converted = [];

        foreach ($rows as $number => $cells) {
            [$row, $errors] = $this->reader->read($cells);

            if ($row === null) {
                $results[$number] = new RowResult(RowOutcome::Rejected, $errors);
            } else {
                $converted[$number] = [$row, $errors];
            }
        }

        $this->importer->prepare(array_column($converted, 0), $this->context);
        $writtenIds = [];

        foreach ($converted as $number => [$row, $errors]) {
            $matches = $this->importer->matches($row);

            // two phones of one customer on two rows: the second must see what the first wrote
            if (array_any($matches, fn (Model $match): bool => isset($writtenIds[$match->getKey()]))) {
                $this->importer->prepare(array_column(array_filter($converted, fn (int $other): bool => $other >= $number, ARRAY_FILTER_USE_KEY), 0), $this->context);
                $matches = $this->importer->matches($row);
                $writtenIds = [];
            }

            $results[$number] = $this->settle($row, $matches, $errors, $expected[$number] ?? []);

            if ($this->writes && $results[$number]->outcome === RowOutcome::Updated) {
                $writtenIds[$matches[0]->getKey()] = true;
            }
        }

        return $results;
    }

    /**
     * @param  list<Model>  $matches
     * @param  list<array{field: string|null, message: string}>  $errors  Conversion errors.
     * @param  list<string>  $expected
     */
    private function settle(ImportRow $row, array $matches, array $errors, array $expected): RowResult
    {
        if ($matches !== [] && !$this->mode->updates()) {
            return new RowResult(RowOutcome::Skipped);
        }

        if (count($matches) > 1) {
            return new RowResult(RowOutcome::Rejected, [$this->matchError(__('import-export::validation.row.key_ambiguous', $this->matchLabel())), ...$errors]);
        }

        $existing = $matches[0] ?? null;

        if ($existing === null && !$this->mode->creates()) {
            return new RowResult(RowOutcome::Rejected, [$this->matchError(__('import-export::validation.row.key_unknown', $this->matchLabel())), ...$errors]);
        }

        if ($existing !== null && $this->mode->creates()) {
            $row = $row->keepingKnownValues();
        }

        $errors = [...$errors, ...$this->validate($row, $existing, array_column($errors, 'field'))];

        if ($errors !== []) {
            return new RowResult(RowOutcome::Rejected, $errors);
        }

        $replaced = $this->importer->changes($existing, $row);

        if ($existing !== null && $replaced === []) {
            return new RowResult(RowOutcome::Unchanged);
        }

        $result = new RowResult(
            $existing === null ? RowOutcome::Created : RowOutcome::Updated,
            record: $existing === null ? null : ['id' => (string) $existing->getKey(), 'name' => (string) $existing->getAttribute($this->definition->nameAttribute)],
            changes: array_map(
                fn (string $field, string|bool|null $from): array => ['field' => $field, 'from' => $from, 'to' => $row->get($field)],
                array_keys($replaced),
                $replaced,
            ),
        );

        if (!$this->writes) {
            return $result;
        }

        if (array_diff($result->fingerprints(), $expected) !== []) {
            return $this->refused(__('import-export::validation.row.changed_since_check'));
        }

        try {
            DB::transaction(fn () => $existing === null
                ? $this->importer->create($row)
                : $this->importer->update($existing, $row));
        } catch (AssertionException $refusal) {
            return $this->refused($refusal->getMessage());
        } catch (QueryException $exception) {
            // classes 22 and 23: this row's data; anything else concerns the whole run
            if (!in_array(substr((string) $exception->getCode(), 0, 2), ['22', '23'], true)) {
                throw $exception;
            }

            report($exception);

            return $this->refused(__('import-export::validation.row.refused_by_database'));
        }

        return $result;
    }

    private function refused(string $message): RowResult
    {
        return new RowResult(RowOutcome::Rejected, [['field' => null, 'message' => $message]]);
    }

    /** @return array{field: string|null, message: string} */
    private function matchError(string $message): array
    {
        return ['field' => $this->matchOn, 'message' => $message];
    }

    /** @return array{field: string} */
    private function matchLabel(): array
    {
        return ['field' => $this->labels[$this->matchOn ?? ''] ?? ''];
    }

    /**
     * @param  list<string|null>  $refusedFields  Already in error: their value is absent, not missing.
     * @return list<array{field: string, message: string}>
     */
    private function validate(ImportRow $row, ?Model $existing, array $refusedFields): array
    {
        $rules = $this->importer->rules($row, $existing);

        foreach ($existing === null ? $this->definition->fields : [] as $name => $field) {
            if ($field->requiredToCreate) {
                $rules[$name] = ['required', ...($rules[$name] ?? [])];
            }
        }

        $errors = [];
        $validator = Validator::make($row->toWrite(), array_diff_key($rules, array_flip(array_filter($refusedFields))), [], $this->labels);

        foreach ($validator->errors()->messages() as $field => $messages) {
            foreach ($messages as $message) {
                $errors[] = ['field' => $field, 'message' => $message];
            }
        }

        return $errors;
    }
}
