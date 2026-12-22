<?php

declare(strict_types=1);

namespace Lahatre\ImportExport\Services;

use Illuminate\Support\Str;
use Lahatre\ImportExport\Data\ImportDefinition;
use Lahatre\ImportExport\Data\LayoutData;
use Lahatre\ImportExport\Enums\DateOrder;
use Lahatre\ImportExport\Enums\ImportEvent;
use Lahatre\ImportExport\Enums\ImportMode;
use Lahatre\ImportExport\Exceptions\ImportException;
use Lahatre\ImportExport\Models\Import;
use Lahatre\ImportExport\Registries\DatasetRegistry;
use Lahatre\ImportExport\Support\CellConverter;
use Lahatre\ImportExport\Support\MappingSuggestion;
use Lahatre\ImportExport\Support\RunStopped;
use Lahatre\ImportExport\Support\Staging;
use Lahatre\ImportExport\ViewData\ColumnWords;
use Lahatre\ImportExport\ViewData\ImportSuggestion;

/** What helps a member say how to read their file, before its check. */
final readonly class MappingAssistant
{
    private const int EARLIER_IMPORTS = 20;

    private const int WORDS = 50;

    public function __construct(
        private DatasetRegistry $datasets,
        private ImportTransitions $importTransitions,
        private ImportWorkspace $workspace,
    ) {}

    /** The choices of the last confirmed import whose columns are all in this file; otherwise what the headers tell. */
    public function suggestion(Import $import): ImportSuggestion
    {
        $definition = $this->datasets->importer($import->dataset)->definition();

        return $this->fromEarlierImports($import, $definition) ?? $this->fromHeaders($import, $definition);
    }

    /**
     * Reads a whole column for a yes/no field.
     *
     * @throws ImportException If the import is past its check, or its file cannot be read.
     */
    public function words(Import $import, string $field, int $column): ColumnWords
    {
        $this->importTransitions->assertAllows($import, ImportEvent::Check);

        try {
            $texts = $this->workspace->temporaryStaging($import, fn (Staging $staging): array => $staging->values($column, self::WORDS + 1));
        } catch (RunStopped $stopped) {
            throw ImportException::fileRefused($stopped->failure);
        }

        $converter = new CellConverter($import->format, DateOrder::DayFirst, LayoutData::fromArray($import->layout)->countsDaysFrom1904);
        $importField = $this->datasets->importer($import->dataset)->definition()->fields[$field];
        $words = [];

        foreach (array_slice($texts, 0, self::WORDS, true) as $cell => $rows) {
            $text = CellConverter::clean((string) $cell);

            if ($text !== null) {
                $word = Str::lower($text);
                $words[$word] ??= ['text' => $text, 'rows' => 0, 'means' => $converter->understand($importField, [], $text)];
                $words[$word]['rows'] += $rows;
            }
        }

        return new ColumnWords(array_values($words), count($texts) <= self::WORDS);
    }

    private function fromEarlierImports(Import $import, ImportDefinition $definition): ?ImportSuggestion
    {
        $earlierImports = Import::query()
            ->where('organization_id', currentOrganizationId())
            ->where('dataset', $import->dataset)
            ->whereKeyNot($import->id)
            ->whereNotNull('confirmed_at')
            ->latest('confirmed_at')
            ->limit(self::EARLIER_IMPORTS)
            ->get(['id', 'columns', 'mapping', 'match_on', 'mode', 'date_order']);

        foreach ($earlierImports as $earlier) {
            // a field may have left the dataset since
            $isCurrent = array_diff_key((array) $earlier->mapping, $definition->fields) === [];
            $mapping = $isCurrent ? MappingSuggestion::fromEarlier((array) $earlier->mapping, $earlier->columns, $import->columns) : null;

            if ($mapping !== null) {
                // repeating a first import that recognized nobody would create every record twice
                $matchOn = $earlier->match_on ?? $this->firstMapped($definition, $mapping);

                if ($matchOn !== null) {
                    // a value for empty cells cannot recognize anybody
                    unset($mapping[$matchOn]['value']);
                }

                $mode = $earlier->match_on === null ? $this->modeFor($matchOn) : ($earlier->mode ?? ImportMode::Create);

                return new ImportSuggestion($mapping, $matchOn, $mode, $earlier->date_order ?? DateOrder::DayFirst, $earlier->id);
            }
        }

        return null;
    }

    private function fromHeaders(Import $import, ImportDefinition $definition): ImportSuggestion
    {
        $mapping = MappingSuggestion::fromHeaders($definition->fields, $import->columns);
        $matchOn = $this->firstMapped($definition, $mapping);

        return new ImportSuggestion($mapping, $matchOn, $this->modeFor($matchOn), DateOrder::DayFirst, null);
    }

    /** @param array<string, array<string, mixed>> $mapping */
    private function firstMapped(ImportDefinition $definition, array $mapping): ?string
    {
        return array_find($definition->matchOn, fn (string $field): bool => isset($mapping[$field]['columns']));
    }

    private function modeFor(?string $matchOn): ImportMode
    {
        return $matchOn === null ? ImportMode::Create : ImportMode::CreateOrUpdate;
    }
}
