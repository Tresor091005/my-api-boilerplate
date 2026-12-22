<?php

declare(strict_types=1);

namespace Lahatre\ImportExport\Support;

use Illuminate\Support\Str;
use Lahatre\ImportExport\Enums\Delimiter;
use Lahatre\ImportExport\Enums\RunFailure;

/** Rewrites a CSV text so DuckDB has nothing to guess: what it guesses wrong, it drops without a word. */
final readonly class CsvRecords
{
    /** Trailing empty cells may exceed the columns an import takes, not this. */
    private const int WIDEST_RECORD = 1_000;

    /**
     * Each record ends with `\n`, and a blank line stays a record: its number is the row a spreadsheet shows.
     *
     * @throws RunStopped If a quoted cell never ends, or a record is too wide.
     *
     * @return int Cells of the widest record.
     */
    public static function rewrite(string $source, string $target, Delimiter $delimiter): int
    {
        $size = (int) filesize($source);
        $input = fopen($source, 'r+');
        $output = fopen($target, 'w');
        // a quoted cell that never ends swallows it with everything before
        $lastRecord = (string) Str::uuid7();
        fseek($input, 0, SEEK_END);
        fwrite($input, "\n{$lastRecord}\n");
        rewind($input);
        $width = 1;

        try {
            while (($cells = fgetcsv($input, null, $delimiter->character(), '"', '')) !== false) {
                if ($cells === [$lastRecord]) {
                    return $width;
                }

                $width = max($width, count($cells));

                if ($width > self::WIDEST_RECORD) {
                    throw new RunStopped(RunFailure::TooManyColumns);
                }

                if (count($cells) === 1 && (string) $cells[0] === '') {
                    fwrite($output, "\"\"\n");
                } else {
                    fputcsv($output, $cells, $delimiter->character(), '"', '', "\n");
                }
            }

            throw new RunStopped(RunFailure::UnreadableFile);
        } finally {
            ftruncate($input, $size);
            fclose($input);
            fclose($output);
        }
    }
}
