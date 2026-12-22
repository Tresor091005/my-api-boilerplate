<?php

declare(strict_types=1);

namespace Lahatre\ImportExport\Support;

use Illuminate\Support\Str;
use Symfony\Component\Process\Exception\ExceptionInterface;
use Symfony\Component\Process\Process;

/**
 * Runs the DuckDB program on the files of one directory.
 *
 * It may only read and write that directory, and its configuration is locked before the query runs.
 * A query always starts with SQL written here: a leading dot would be a command of the program.
 */
final readonly class DuckDb
{
    /**
     * @param  string|null  $database  Database file of the directory; null works in memory.
     *
     * @throws DuckDbFailed
     *
     * @return list<array<string, mixed>>
     */
    public function query(string $directory, string $sql, ?string $database = null, bool $excel = false): array
    {
        $process = new Process(
            [
                (string) config('import-export.duckdb.binary'),
                '-no-init', '-batch', '-bail', '-jsonlines',
                $database === null ? ':memory:' : "{$directory}/{$database}",
                '-c', $this->prelude($directory, $excel).$sql,
            ],
            $directory,
            $this->emptyEnvironment($directory),
            timeout: (float) config('import-export.duckdb.timeout'),
        );

        try {
            $process->run();
        } catch (ExceptionInterface $exception) {
            throw new DuckDbFailed($exception->getMessage(), $exception->getCode(), previous: $exception);
        }

        if (!$process->isSuccessful()) {
            // the following lines quote the user's file, which has no place in a log
            throw new DuckDbFailed(Str::limit(strtok($process->getErrorOutput(), "\n") ?: 'DuckDB stopped without a message.', 500));
        }

        $rows = [];

        foreach (explode("\n", $process->getOutput()) as $line) {
            if ($line !== '') {
                $rows[] = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            }
        }

        return $rows;
    }

    public static function literal(string $value): string
    {
        return "'".str_replace(["\0", "'"], ['', "''"], $value)."'";
    }

    public static function identifier(string $value): string
    {
        return '"'.str_replace(["\0", '"'], ['', '""'], $value).'"';
    }

    private function prelude(string $directory, bool $excel): string
    {
        $path = self::literal($directory);

        return ($excel ? 'LOAD '.self::literal((string) config('import-export.duckdb.excel_extension')).'; ' : '')
            .'SET memory_limit = '.self::literal((string) config('import-export.duckdb.memory_limit')).'; '
            .'SET threads = '.(int) config('import-export.duckdb.threads').'; '
            ."SET temp_directory = {$path}; "
            .'SET max_temp_directory_size = '.self::literal((string) config('import-export.duckdb.temporary_limit')).'; '
            .'SET allowed_directories = ['.self::literal("{$directory}/").']; '
            .'SET enable_external_access = false; '
            .'SET lock_configuration = true; ';
    }

    /**
     * The worker's variables hold credentials the program has no use for.
     *
     * @return array<string, string|false>
     */
    private function emptyEnvironment(string $directory): array
    {
        return [...array_fill_keys(array_keys([...getenv(), ...$_ENV, ...$_SERVER]), false), 'HOME' => $directory];
    }
}
