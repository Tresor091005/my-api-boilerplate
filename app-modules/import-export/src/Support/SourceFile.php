<?php

declare(strict_types=1);

namespace Lahatre\ImportExport\Support;

use Lahatre\ImportExport\Data\LayoutData;
use Lahatre\ImportExport\Enums\Delimiter;
use Lahatre\ImportExport\Enums\FileFormat;
use Lahatre\ImportExport\Enums\RunFailure;
use SimpleXMLElement;
use ZipArchive;

/**
 * A user's file in a local directory, made ready for DuckDB: known format, bounded size, UTF-8 text.
 */
final readonly class SourceFile
{
    private const int LAST_EXCEL_ROW = 1_048_576;

    private const int WORKBOOK_INDEX_BYTES = 1_048_576;

    private const int SAMPLED_RECORDS = 20;

    private function __construct(
        public string $directory,
        public string $name,
        public FileFormat $format,
    ) {}

    /** @throws RunStopped If the file is neither an Excel workbook nor text, or is too large once uncompressed. */
    public static function open(string $directory, string $name): self
    {
        $path = "{$directory}/{$name}";
        $start = (string) file_get_contents($path, length: 4096);

        if (str_starts_with($start, "PK\x03\x04")) {
            self::assertReadableWorkbook($path);

            return new self($directory, $name, FileFormat::Xlsx);
        }

        self::convertToUtf8($path, $start);
        self::endLinesWithLineFeeds($path);

        return new self($directory, $name, FileFormat::Csv);
    }

    /** @return list<string> Sheet names, empty for a CSV file. */
    public function sheets(): array
    {
        return array_map(
            fn (SimpleXMLElement $sheet): string => (string) $sheet['name'],
            $this->workbookIndex('//*[local-name()="sheet"]'),
        );
    }

    /** Whether the day numbers of the workbook start in 1904, as Excel for Mac used to write them. */
    public function countsDaysFrom1904(): bool
    {
        $properties = $this->workbookIndex('//*[local-name()="workbookPr"]')[0] ?? null;

        return in_array((string) ($properties['date1904'] ?? ''), ['1', 'true'], true);
    }

    /** The delimiter that splits the first records into the same number of cells most often. */
    public function detectDelimiter(): Delimiter
    {
        $best = Delimiter::Comma;
        $bestScore = 0;

        foreach (Delimiter::cases() as $delimiter) {
            $stream = fopen("{$this->directory}/{$this->name}", 'r');
            $widths = [];

            while (count($widths) < self::SAMPLED_RECORDS
                && ($record = fgetcsv($stream, null, $delimiter->character(), '"', '')) !== false) {
                $widths[] = count($record);
            }

            fclose($stream);
            $occurrences = array_count_values(array_filter($widths, fn (int $width): bool => $width > 1));
            $score = $occurrences === [] ? 0 : max(array_map(fn (int $width, int $times): int => ($width - 1) * $times, array_keys($occurrences), $occurrences));

            if ($score > $bestScore) {
                [$best, $bestScore] = [$delimiter, $score];
            }
        }

        return $best;
    }

    /**
     * Rows as `n` (row number, as a spreadsheet shows it) and `cells` (raw texts by position).
     * Every option is explicit: DuckDB's defaults stop at a blank row, drop columns without a header,
     * and take rows starting with `#` for comments.
     *
     * One more column than allowed is read, to refuse a wider file instead of cutting it.
     *
     * @throws RunStopped If the records of a CSV file cannot be told apart.
     */
    public function selectRows(LayoutData $layout, ?int $lastRow = null): string
    {
        if ($this->format === FileFormat::Xlsx) {
            $path = DuckDb::literal("{$this->directory}/{$this->name}");
            $range = 'A1:'.$this->columnLetters((int) config('import-export.limits.columns') + 1).($lastRow ?? self::LAST_EXCEL_ROW);
            $source = "read_xlsx({$path}, all_varchar = true, header = false, stop_at_empty = false, range = '{$range}', sheet = ".DuckDb::literal((string) $layout->sheet).')';
        } else {
            $delimiter = $layout->delimiter ?? Delimiter::Comma;
            $records = $this->recordsName();
            $width = CsvRecords::rewrite("{$this->directory}/{$this->name}", "{$this->directory}/{$records}", $delimiter);
            $columns = implode(', ', array_map(fn (int $position): string => "'c{$position}': 'VARCHAR'", range(1, $width)));
            $source = 'read_csv('.DuckDb::literal("{$this->directory}/{$records}").", auto_detect = false, columns = {{$columns}}, header = false, "
                .'delim = '.DuckDb::literal($delimiter->character()).", quote = '\"', escape = '\"', new_line = '\\n', comment = '', null_padding = true, parallel = false)";
        }

        return "SELECT row_number() OVER () AS n, list_value(*COLUMNS(*)) AS cells FROM {$source}".($lastRow === null ? '' : " LIMIT {$lastRow}");
    }

    /** The file `selectRows()` writes beside a CSV file. */
    public function recordsName(): string
    {
        return "{$this->name}.records";
    }

    /** @return list<SimpleXMLElement> */
    private function workbookIndex(string $path): array
    {
        if ($this->format !== FileFormat::Xlsx) {
            return [];
        }

        $archive = new ZipArchive;
        $archive->open("{$this->directory}/{$this->name}", ZipArchive::RDONLY);
        $index = simplexml_load_string((string) $archive->getFromName('xl/workbook.xml', self::WORKBOOK_INDEX_BYTES), options: LIBXML_NONET | LIBXML_NOERROR);
        $archive->close();

        return $index === false ? [] : array_values($index->xpath($path) ?: []);
    }

    private function columnLetters(int $position): string
    {
        $letters = '';

        for (; $position > 0; $position = intdiv($position - 1, 26)) {
            $letters = chr(65 + ($position - 1) % 26).$letters;
        }

        return $letters;
    }

    /** @throws RunStopped */
    private static function assertReadableWorkbook(string $path): void
    {
        $archive = new ZipArchive;

        if ($archive->open($path, ZipArchive::RDONLY) !== true || $archive->locateName('xl/workbook.xml') === false) {
            throw new RunStopped(RunFailure::UnreadableFile);
        }

        $size = 0;

        for ($index = 0; $index < $archive->numFiles; $index++) {
            $size += (int) ($archive->statIndex($index)['size'] ?? 0);
        }

        $archive->close();

        if ($size > (int) config('import-export.limits.uncompressed_size')) {
            throw new RunStopped(RunFailure::TooManyRows);
        }
    }

    /**
     * UTF-16 is known by its mark; other text that is not valid UTF-8 is read as Windows-1252, what Excel writes.
     *
     * @throws RunStopped
     */
    private static function convertToUtf8(string $path, string $start): void
    {
        $isUtf16 = str_starts_with($start, "\xFF\xFE") || str_starts_with($start, "\xFE\xFF");

        if (!$isUtf16 && str_contains($start, "\0")) {
            throw new RunStopped(RunFailure::UnreadableFile);
        }

        if (!$isUtf16 && self::isUtf8($path)) {
            return;
        }

        $source = fopen($path, 'r');
        $target = fopen("{$path}.utf8", 'w');
        stream_filter_append($source, $isUtf16 ? 'convert.iconv.UTF-16/UTF-8' : 'convert.iconv.WINDOWS-1252/UTF-8//IGNORE', STREAM_FILTER_READ);
        $copied = stream_copy_to_stream($source, $target);
        fclose($source);
        fclose($target);

        if ($copied === false || $copied === 0) {
            throw new RunStopped(RunFailure::UnreadableFile);
        }

        rename("{$path}.utf8", $path);
    }

    /** Old Mac files end their lines with a carriage return alone, which would make them a single record. */
    private static function endLinesWithLineFeeds(string $path): void
    {
        $start = (string) file_get_contents($path, length: 65_536);

        if (str_contains($start, "\r") && !str_contains($start, "\n")) {
            file_put_contents($path, str_replace("\r", "\n", (string) file_get_contents($path)));
        }
    }

    private static function isUtf8(string $path): bool
    {
        $stream = fopen($path, 'r');

        try {
            while (($line = fgets($stream)) !== false) {
                if (!mb_check_encoding($line, 'UTF-8')) {
                    return false;
                }
            }

            return true;
        } finally {
            fclose($stream);
        }
    }
}
