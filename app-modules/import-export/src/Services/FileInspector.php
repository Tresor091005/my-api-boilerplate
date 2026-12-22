<?php

declare(strict_types=1);

namespace Lahatre\ImportExport\Services;

use Illuminate\Support\Str;
use Lahatre\ImportExport\Data\LayoutData;
use Lahatre\ImportExport\Enums\FileFormat;
use Lahatre\ImportExport\Enums\RunFailure;
use Lahatre\ImportExport\Support\CellConverter;
use Lahatre\ImportExport\Support\DuckDb;
use Lahatre\ImportExport\Support\DuckDbFailed;
use Lahatre\ImportExport\Support\RunStopped;
use Lahatre\ImportExport\Support\SourceFile;
use Lahatre\ImportExport\ViewData\Inspection;

/** Reads the first rows of a file to find its table: header row, column names, sample. */
final readonly class FileInspector
{
    public const int LAST_HEADER_ROW = 50;

    private const int PREVIEW_ROWS = 20;

    private const int PREVIEW_CHARACTERS = 200;

    /** Rows searched for the header when the user did not give it. */
    private const int HEADER_SEARCH_ROWS = 20;

    public function __construct(private DuckDb $duckDb) {}

    /** @throws RunStopped If the file cannot be read, has no row under its header, or is too wide. */
    public function inspect(SourceFile $source, LayoutData $requested): Inspection
    {
        $sheets = $source->sheets();
        $layout = LayoutData::fromArray([
            'sheet'          => $requested->sheet ?? $sheets[0] ?? null,
            'delimiter'      => $source->format === FileFormat::Csv ? ($requested->delimiter ?? $source->detectDelimiter())->value : null,
            'days_from_1904' => $source->countsDaysFrom1904(),
        ]);

        if ($source->format === FileFormat::Xlsx && !in_array($layout->sheet, $sheets, true)) {
            throw new RunStopped(RunFailure::UnreadableFile);
        }

        $rows = $this->firstRows($source, $layout, ($requested->headerRow ?? self::HEADER_SEARCH_ROWS) + self::PREVIEW_ROWS);
        $headerRow = $requested->headerRow ?? $this->findHeaderRow($rows);
        $width = max([0, ...array_map($this->width(...), $rows)]);
        $preview = array_slice(array_filter($rows, fn (int $row): bool => $row > $headerRow, ARRAY_FILTER_USE_KEY), 0, self::PREVIEW_ROWS, true);

        if ($preview === []) {
            throw new RunStopped(RunFailure::NoRows);
        }

        if ($width > (int) config('import-export.limits.columns')) {
            throw new RunStopped(RunFailure::TooManyColumns);
        }

        return new Inspection(
            format: $source->format,
            layout: LayoutData::fromArray([...$layout->toArray(), 'header_row' => $headerRow]),
            sheets: $sheets,
            columns: array_map(fn (int $position): array => [
                'position' => $position,
                'name'     => Str::limit($rows[$headerRow][$position - 1] ?? __('import-export::messages.unnamed_column', ['position' => $position]), self::PREVIEW_CHARACTERS),
            ], range(1, $width)),
            preview: array_map(fn (int $row, array $cells): array => [
                'row'   => $row,
                'cells' => array_map(
                    fn (?string $cell): ?string => $cell === null ? null : Str::limit($cell, self::PREVIEW_CHARACTERS),
                    array_pad(array_slice($cells, 0, $width), $width, null),
                ),
            ], array_keys($preview), $preview),
        );
    }

    /**
     * Cleaned cells by row number, blank rows left out.
     *
     * @throws RunStopped
     *
     * @return array<int, list<string|null>>
     */
    private function firstRows(SourceFile $source, LayoutData $layout, int $count): array
    {
        try {
            $rows = $this->duckDb->query($source->directory, $source->selectRows($layout, $count), excel: $source->format === FileFormat::Xlsx);
        } catch (DuckDbFailed $exception) {
            report($exception);

            throw new RunStopped(RunFailure::UnreadableFile);
        }

        $cells = [];

        foreach ($rows as $row) {
            $cells[(int) $row['n']] = array_map(CellConverter::clean(...), $row['cells']);
        }

        return array_filter($cells, fn (array $row): bool => $this->width($row) > 0);
    }

    /** @param list<string|null> $cells */
    private function width(array $cells): int
    {
        $filled = array_keys(array_filter($cells, fn (?string $cell): bool => $cell !== null));

        return $filled === [] ? 0 : max($filled) + 1;
    }

    /**
     * The first row filled more than half as much as the fullest one: titles above a table fill few cells.
     *
     * @param  array<int, list<string|null>>  $rows
     */
    private function findHeaderRow(array $rows): int
    {
        $filled = array_map(fn (array $cells): int => count(array_filter($cells, fn (?string $cell): bool => $cell !== null)), $rows);
        $fullest = max([0, ...$filled]);

        foreach ($filled as $row => $count) {
            if ($row <= self::LAST_HEADER_ROW && $count * 2 > $fullest) {
                return $row;
            }
        }

        return (int) (array_key_first($rows) ?? 1);
    }
}
