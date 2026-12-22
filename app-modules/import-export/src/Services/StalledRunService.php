<?php

declare(strict_types=1);

namespace Lahatre\ImportExport\Services;

use Lahatre\ImportExport\Enums\ExportStatus;
use Lahatre\ImportExport\Enums\ImportStatus;
use Lahatre\ImportExport\Enums\RunFailure;
use Lahatre\ImportExport\Models\Export;
use Lahatre\ImportExport\Models\Import;

/** Fails the runs whose job was lost with its queue: an import can then be resumed, and all of them purged. */
final readonly class StalledRunService
{
    public function __construct(
        private ImportRunner $importRunner,
        private ExportRunner $exportRunner,
    ) {}

    /** @return int Runs failed. */
    public function fail(): int
    {
        $count = 0;
        $lastMove = now()->subSeconds((int) config('import-export.run.stalled_after'));

        foreach (Import::query()->whereIn('status', [ImportStatus::Checking, ImportStatus::Importing])->where('updated_at', '<', $lastMove)->lazyById(100) as $import) {
            $this->importRunner->fail($import->id, $import->run, RunFailure::Unexpected);
            $count++;
        }

        foreach (Export::query()->where('status', ExportStatus::Pending)->where('updated_at', '<', $lastMove)->lazyById(100) as $export) {
            $this->exportRunner->fail($export->id, RunFailure::Unexpected);
            $count++;
        }

        return $count;
    }
}
