<?php

declare(strict_types=1);

namespace Lahatre\ImportExport\Services;

use Illuminate\Support\Facades\Storage;
use Lahatre\ImportExport\Enums\ExportStatus;
use Lahatre\ImportExport\Enums\ImportStatus;
use Lahatre\ImportExport\Models\ExpectedWrite;
use Lahatre\ImportExport\Models\Export;
use Lahatre\ImportExport\Models\Import;
use Lahatre\ImportExport\Models\Rejection;

/** Deletes what imports and exports hold of the organizations' data once it has served; the counters stay. */
final readonly class PurgeService
{
    public function __construct(private ImportWorkspace $workspace) {}

    /** @return array{imports: int, exports: int} */
    public function purge(): array
    {
        $this->workspace->discardAbandoned();

        return ['imports' => $this->purgeImports(), 'exports' => $this->purgeExports()];
    }

    private function purgeImports(): int
    {
        $count = 0;
        $expired = Import::query()
            ->whereNull('purged_at')
            ->whereNotIn('status', [ImportStatus::Checking, ImportStatus::Importing])
            ->where('updated_at', '<', now()->subDays((int) config('import-export.retention_days.imports')))
            ->lazyById(100);

        foreach ($expired as $import) {
            $this->deleteDirectory((string) $import->file_path);

            foreach ([Rejection::class, ExpectedWrite::class] as $model) {
                $model::query()
                    ->where('organization_id', $import->organization_id)
                    ->where('import_id', $import->id)
                    ->delete();
            }

            if (in_array($import->status, [ImportStatus::Draft, ImportStatus::Checked, ImportStatus::Failed], true)) {
                $import->status = ImportStatus::Cancelled;
                $import->cancelled_at = now();
            }

            $import->file_path = null;
            $import->rejections_path = null;
            $import->preview = null;
            $import->result_preview = null;
            $import->purged_at = now();
            $import->save();
            $count++;
        }

        return $count;
    }

    private function purgeExports(): int
    {
        $count = 0;
        $expired = Export::query()
            ->whereNull('purged_at')
            ->where('status', '<>', ExportStatus::Pending)
            ->where('updated_at', '<', now()->subDays((int) config('import-export.retention_days.exports')))
            ->lazyById(100);

        foreach ($expired as $export) {
            $this->deleteDirectory((string) $export->file_path);
            $export->file_path = null;
            $export->purged_at = now();
            $export->save();
            $count++;
        }

        return $count;
    }

    private function deleteDirectory(string $filePath): void
    {
        if ($filePath !== '') {
            Storage::disk((string) config('import-export.disk'))->deleteDirectory(dirname($filePath));
        }
    }
}
