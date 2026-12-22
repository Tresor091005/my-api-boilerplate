<?php

declare(strict_types=1);

namespace Lahatre\ImportExport\Support;

use Carbon\CarbonInterface;
use Lahatre\ImportExport\Data\ExportColumn;
use Lahatre\ImportExport\Enums\Delimiter;
use Lahatre\ImportExport\Enums\FieldType;
use Lahatre\ImportExport\Enums\FileFormat;
use Lahatre\ImportExport\Enums\RunFailure;

/** Writes rows as a file a spreadsheet opens as is. */
final readonly class TableWriter
{
    private const int EXCEL_ROWS_UNDER_HEADER = 1_048_575;

    public function __construct(private DuckDb $duckDb) {}

    /**
     * @param  list<ExportColumn>  $columns
     * @param  iterable<list<string|bool|CarbonInterface|null>>  $rows  Values in the order of the columns.
     *
     * @throws RunStopped If Excel cannot hold that many rows.
     * @throws DuckDbFailed
     *
     * @return int Rows written, header not counted.
     */
    public function write(string $directory, string $name, FileFormat $format, Delimiter $delimiter, array $columns, iterable $rows): int
    {
        return $format === FileFormat::Csv
            ? $this->writeCsv("{$directory}/{$name}", $delimiter, $columns, $rows)
            : $this->writeWorkbook($directory, $name, $columns, $rows);
    }

    /**
     * @param  list<ExportColumn>  $columns
     * @param  iterable<list<string|bool|CarbonInterface|null>>  $rows
     */
    private function writeCsv(string $path, Delimiter $delimiter, array $columns, iterable $rows): int
    {
        $stream = fopen($path, 'w');
        fwrite($stream, "\u{FEFF}");
        fputcsv($stream, array_map($this->protect(...), array_column($columns, 'label')), $delimiter->character(), '"', '', "\r\n");
        $count = 0;

        foreach ($rows as $row) {
            fputcsv($stream, array_map(
                fn (mixed $value): ?string => is_bool($value) ? ($value ? 'yes' : 'no') : $this->protect($this->text($value)),
                $row,
            ), $delimiter->character(), '"', '', "\r\n");
            $count++;
        }

        fclose($stream);

        return $count;
    }

    /**
     * @param  list<ExportColumn>  $columns
     * @param  iterable<list<string|bool|CarbonInterface|null>>  $rows
     */
    private function writeWorkbook(string $directory, string $name, array $columns, iterable $rows): int
    {
        $stream = fopen("{$directory}/{$name}.rows", 'w');
        $count = 0;

        foreach ($rows as $row) {
            if (++$count > self::EXCEL_ROWS_UNDER_HEADER) {
                fclose($stream);

                throw new RunStopped(RunFailure::TooManyRows);
            }

            fputcsv($stream, array_map(
                fn (mixed $value): ?string => is_bool($value) ? ($value ? 'true' : 'false') : $this->text($value),
                $row,
            ), escape: '');
        }

        fclose($stream);
        $types = [];
        $selected = [];

        foreach ($columns as $index => $column) {
            $types[] = "'c{$index}': '".match ($column->type) {
                FieldType::Boolean => 'BOOLEAN',
                FieldType::Date    => 'DATE',
                default            => 'VARCHAR',
            }."'";
            $selected[] = "c{$index} AS ".DuckDb::identifier($column->label);
        }

        $this->duckDb->query(
            $directory,
            'COPY (SELECT '.implode(', ', $selected).' FROM read_csv('.DuckDb::literal("{$directory}/{$name}.rows")
                .", auto_detect = false, header = false, delim = ',', quote = '\"', escape = '\"', parallel = false, columns = {".implode(', ', $types).'})) '
                .'TO '.DuckDb::literal("{$directory}/{$name}").' (FORMAT xlsx, HEADER true)',
            excel: true,
        );

        return $count;
    }

    /** Characters an Excel file cannot hold are dropped. */
    private function text(string|CarbonInterface|null $value): ?string
    {
        return $value instanceof CarbonInterface
            ? $value->toDateString()
            : ($value === null ? null : preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $value));
    }

    /** A leading quote keeps a spreadsheet from running a text as a formula. */
    private function protect(?string $text): ?string
    {
        return $text !== null && preg_match('/^[=+\-@\t\r]/', $text) === 1 ? "'{$text}" : $text;
    }
}
