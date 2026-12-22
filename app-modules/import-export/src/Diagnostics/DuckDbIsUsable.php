<?php

declare(strict_types=1);

namespace Lahatre\ImportExport\Diagnostics;

use Lahatre\ImportExport\Services\ImportWorkspace;
use Lahatre\ImportExport\Support\DuckDb;
use Laravel\Doctor\Diagnostic;
use Laravel\Doctor\Results\DiagnosticResult;
use Laravel\Doctor\Results\Message;
use Throwable;

class DuckDbIsUsable extends Diagnostic
{
    public string $name = 'DuckDB is usable';

    public string $group = 'environment';

    public function __construct(
        private readonly DuckDb $duckDb,
        private readonly ImportWorkspace $workspace,
    ) {}

    /** @return array<string, string|Message> */
    protected function messages(): array
    {
        return [
            'unusable' => Message::make(
                summary: 'DuckDB cannot write and read an Excel file, so imports and exports fail.',
                remediation: 'Rebuild the Docker image, which installs DuckDB and its Excel extension, or correct DUCKDB_BINARY and DUCKDB_EXCEL_EXTENSION.',
            ),
            'usable' => 'DuckDB writes and reads Excel files.',
        ];
    }

    public function check(): DiagnosticResult
    {
        try {
            $this->workspace->temporary(function (string $directory): void {
                $file = DuckDb::literal("{$directory}/probe.xlsx");
                $this->duckDb->query($directory, "COPY (SELECT 1 AS probe) TO {$file} (FORMAT xlsx); SELECT * FROM read_xlsx({$file})", excel: true);
            });
        } catch (Throwable $exception) {
            return $this->fail('unusable')->withDetails($exception->getMessage());
        }

        return $this->pass('usable');
    }
}
