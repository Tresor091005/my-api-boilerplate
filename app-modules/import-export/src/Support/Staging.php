<?php

declare(strict_types=1);

namespace Lahatre\ImportExport\Support;

/** The rows of a file held in a DuckDB database: every row that is not blank, header and titles included. */
final readonly class Staging
{
    public function __construct(
        private DuckDb $duckDb,
        private string $directory,
        private string $database,
        private int $headerRow,
    ) {}

    /** @return array{rows: int, is_too_wide: bool} Rows under the header, and whether one of them holds text past the last allowed column. */
    public function measure(int $allowedColumns): array
    {
        $firstRefused = $allowedColumns + 1;
        $measured = $this->query("SELECT count(*) AS total, coalesce(bool_or(len(list_filter(cells[{$firstRefused}:], lambda cell: trim(coalesce(cell, '')) <> '')) > 0), false) AS is_too_wide FROM cells WHERE n > {$this->headerRow}")[0];

        return ['rows' => (int) $measured['total'], 'is_too_wide' => (bool) $measured['is_too_wide']];
    }

    /**
     * The next rows under the header, reduced to the given columns.
     *
     * @param  list<int>  $positions  Columns, counted from 1.
     * @return array<int, array<int, string|null>> Cells by position, by row number.
     */
    public function page(int $after, int $limit, array $positions): array
    {
        $after = max($after, $this->headerRow);
        $rows = $this->query("SELECT n, {$this->only($positions)} AS cells FROM cells WHERE n > {$after} ORDER BY n LIMIT {$limit}");

        return array_map(
            fn (array $cells): array => array_combine($positions, $cells),
            array_column($rows, 'cells', 'n'),
        );
    }

    /** @return array<string, int> The different texts of a column with their rows, the most frequent first. */
    public function values(int $position, int $limit): array
    {
        return array_map(intval(...), array_column(
            $this->query("SELECT cells[{$position}] AS cell, count(*) AS total FROM cells WHERE n > {$this->headerRow} AND trim(coalesce(cells[{$position}], '')) <> '' GROUP BY cell ORDER BY total DESC, cell LIMIT {$limit}"),
            'total',
            'cell',
        ));
    }

    /**
     * @param  list<int>  $numbers
     * @return array<int, list<string|null>> Whole rows by row number.
     */
    public function rows(array $numbers): array
    {
        return array_column($this->query('SELECT n, cells FROM cells WHERE n IN ('.implode(', ', array_map(intval(...), $numbers)).') ORDER BY n'), 'cells', 'n');
    }

    /** @param list<int> $positions */
    private function only(array $positions): string
    {
        return 'list_value('.implode(', ', array_map(fn (int $position): string => "cells[{$position}]", $positions)).')';
    }

    /** @return list<array<string, mixed>> */
    private function query(string $sql): array
    {
        return $this->duckDb->query($this->directory, $sql, $this->database);
    }
}
