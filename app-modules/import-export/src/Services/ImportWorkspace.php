<?php

declare(strict_types=1);

namespace Lahatre\ImportExport\Services;

use Closure;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Lahatre\ImportExport\Data\LayoutData;
use Lahatre\ImportExport\Enums\FileFormat;
use Lahatre\ImportExport\Enums\RunFailure;
use Lahatre\ImportExport\Models\Import;
use Lahatre\ImportExport\Support\DuckDb;
use Lahatre\ImportExport\Support\DuckDbFailed;
use Lahatre\ImportExport\Support\RunStopped;
use Lahatre\ImportExport\Support\SourceFile;
use Lahatre\ImportExport\Support\Staging;
use RuntimeException;

/** Local directories where files are read and written. Nothing in them is worth keeping. */
final readonly class ImportWorkspace
{
    private const string TOO_MUCH_TEXT = 'The cells hold too much text.';

    public function __construct(private DuckDb $duckDb) {}

    /**
     * Gives the callback a new directory, deleted afterwards.
     *
     * @template TResult
     *
     * @param  Closure(string): TResult  $callback
     * @return TResult
     */
    public function temporary(Closure $callback): mixed
    {
        $this->discardAbandoned();
        $directory = $this->path('tmp-'.Str::uuid7());
        File::ensureDirectoryExists($directory, 0700);

        try {
            return $callback($directory);
        } finally {
            File::deleteDirectory($directory);
        }
    }

    /**
     * The staged rows of the import, staged again when this machine does not have them.
     *
     * @throws RunStopped If the file cannot be read.
     */
    public function staging(Import $import): Staging
    {
        $layout = LayoutData::fromArray($import->layout);
        $directory = $this->path($import->id);
        $database = 'staging-'.hash('xxh128', "{$layout->sheet}|{$layout->delimiter?->value}").'.duckdb';

        if (!is_file("{$directory}/{$database}")) {
            $this->discardAbandoned();
            $this->stage($import, $layout, $directory, $database);
        }

        return new Staging($this->duckDb, $directory, $database, (int) $layout->headerRow);
    }

    /**
     * Gives the callback the staged rows of the import, deleted afterwards: for a request, which no job follows.
     *
     * @template TResult
     *
     * @param  Closure(Staging): TResult  $callback
     *
     * @throws RunStopped If the file cannot be read.
     *
     * @return TResult
     */
    public function temporaryStaging(Import $import, Closure $callback): mixed
    {
        return $this->temporary(function (string $directory) use ($import, $callback): mixed {
            $layout = LayoutData::fromArray($import->layout);
            $this->stage($import, $layout, $directory, 'staging.duckdb');

            return $callback(new Staging($this->duckDb, $directory, 'staging.duckdb', (int) $layout->headerRow));
        });
    }

    public function discard(string $importId): void
    {
        File::deleteDirectory($this->path($importId));
    }

    /** Deletes the directories left behind on this machine more than a day ago; no other machine can. */
    public function discardAbandoned(): void
    {
        $root = (string) config('import-export.work_path');

        foreach (is_dir($root) ? File::directories($root) : [] as $directory) {
            if (File::lastModified($directory) < now()->subDay()->getTimestamp()) {
                File::deleteDirectory($directory);
            }
        }
    }

    /** Copies a stored file into a local directory. */
    public function fetch(string $storedPath, string $localPath): void
    {
        $source = Storage::disk((string) config('import-export.disk'))->readStream($storedPath);

        if ($source === null) {
            throw new RuntimeException("The stored file [{$storedPath}] cannot be read.");
        }

        $target = fopen($localPath, 'w');
        stream_copy_to_stream($source, $target);
        fclose($source);
        fclose($target);
    }

    /** Built under another name then renamed: a worker never sees a database half written. */
    private function stage(Import $import, LayoutData $layout, string $directory, string $database): void
    {
        File::ensureDirectoryExists($directory, 0700);
        $draft = 'draft-'.Str::uuid7();
        $this->fetch((string) $import->file_path, "{$directory}/{$draft}");
        $source = SourceFile::open($directory, $draft);

        try {
            $this->duckDb->query(
                $directory,
                $this->stagingQuery($source, $layout),
                "{$draft}.duckdb",
                excel: $source->format === FileFormat::Xlsx,
            );
        } catch (DuckDbFailed $exception) {
            if (str_contains($exception->getMessage(), self::TOO_MUCH_TEXT)) {
                throw new RunStopped(RunFailure::TooManyRows);
            }

            report($exception);

            throw new RunStopped(RunFailure::UnreadableFile);
        }

        rename("{$directory}/{$draft}.duckdb", "{$directory}/{$database}");
        File::delete(["{$directory}/{$draft}", "{$directory}/{$source->recordsName()}"]);
    }

    /** Stops as soon as the file proves too large: a small workbook may repeat one long text in every cell. */
    private function stagingQuery(SourceFile $source, LayoutData $layout): string
    {
        $allowedBytes = (int) config('import-export.limits.uncompressed_size');
        $allowedRows = (int) config('import-export.limits.rows') + (int) $layout->headerRow + 1;

        return 'CREATE TABLE cells AS SELECT n, cells FROM ('
            ."SELECT n, cells, sum(list_sum(list_transform(cells, lambda cell: strlen(coalesce(cell, ''))))) OVER (ROWS UNBOUNDED PRECEDING) AS bytes "
            ."FROM ({$source->selectRows($layout)})) "
            ."WHERE CASE WHEN bytes > {$allowedBytes} THEN error(".DuckDb::literal(self::TOO_MUCH_TEXT).') '
            ."ELSE len(list_filter(cells, lambda cell: trim(coalesce(cell, '')) <> '')) > 0 END "
            ."LIMIT {$allowedRows}";
    }

    private function path(string $name): string
    {
        return rtrim((string) config('import-export.work_path'), '/')."/{$name}";
    }
}
