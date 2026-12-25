<?php

declare(strict_types=1);

namespace Lahatre\ImportExport\Services;

use Closure;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Lahatre\ImportExport\Data\ImportCheckData;
use Lahatre\ImportExport\Data\ImportFilterData;
use Lahatre\ImportExport\Data\ImportUploadData;
use Lahatre\ImportExport\Data\LayoutData;
use Lahatre\ImportExport\Data\RejectionFilterData;
use Lahatre\ImportExport\Enums\ImportEvent;
use Lahatre\ImportExport\Exceptions\ImportException;
use Lahatre\ImportExport\Jobs\RunImport;
use Lahatre\ImportExport\Models\ExpectedWrite;
use Lahatre\ImportExport\Models\Import;
use Lahatre\ImportExport\Models\Rejection;
use Lahatre\ImportExport\Support\RunStopped;
use Lahatre\ImportExport\Support\SourceFile;
use Lahatre\ImportExport\ViewData\Inspection;
use Throwable;

/** The gestures of a member on an import. The jobs they queue are in ImportRunner. */
final readonly class ImportService
{
    public function __construct(
        private FileInspector $fileInspector,
        private ImportWorkspace $workspace,
        private ImportTransitions $importTransitions,
        private DatasetAccess $datasetAccess,
    ) {}

    /** @return CursorPaginator<int, Import> */
    public function paginate(ImportFilterData $filters): CursorPaginator
    {
        $query = Import::query()
            ->where('organization_id', currentOrganizationId())
            ->whereIn('dataset', $this->datasetAccess->visibleImports())
            ->when($filters->dataset, fn (Builder $query, string $dataset): Builder => $query->where('dataset', $dataset))
            ->when($filters->status, fn (Builder $query, string $status): Builder => $query->where('status', $status));

        return stableCursorPaginate($query, $filters);
    }

    /** @return CursorPaginator<int, Rejection> */
    public function paginateRejections(Import $import, RejectionFilterData $filters): CursorPaginator
    {
        $query = Rejection::query()
            ->where('organization_id', currentOrganizationId())
            ->where('import_id', $import->id);

        return stableCursorPaginate($query, $filters);
    }

    /**
     * Reads the first rows of the file, then keeps it for the check to come.
     *
     * @throws ImportException If the file cannot be read, has no row, is too wide, or cannot be stored.
     */
    public function upload(ImportUploadData $data): Import
    {
        $inspection = $this->inspect(
            fn (string $path): bool => copy($data->file->getRealPath(), $path),
            LayoutData::fromArray([]),
        );
        $import = new Import([
            'organization_id' => currentOrganizationId(),
            'dataset'         => $data->dataset,
            'original_name'   => $this->displayName($data->file),
            'format'          => $inspection->format,
            'size'            => (int) $data->file->getSize(),
            'created_by'      => $this->currentMemberRoleId(),
        ]);
        $import->id = (string) Str::uuid7();
        $this->describe($import, $inspection);
        $path = Storage::disk((string) config('import-export.disk'))->putFileAs(
            "organizations/{$import->organization_id}/import-export/imports/{$import->id}",
            $data->file,
            "source.{$inspection->format->value}",
        );

        if ($path === false) {
            throw ImportException::fileNotStored();
        }

        $import->file_path = $path;

        try {
            $import->save();
        } catch (Throwable $exception) {
            // without its import, no purge would ever find the file
            Storage::disk((string) config('import-export.disk'))->deleteDirectory(dirname($path));

            throw $exception;
        }

        return $import;
    }

    /**
     * Reads the file again with another sheet, header row or delimiter; the mapping starts over.
     *
     * @throws ImportException If the import is past its check, or no table is found there.
     */
    public function changeLayout(Import $import, LayoutData $layout): Import
    {
        return $this->withLockedImport($import, function (Import $import) use ($layout): void {
            $this->importTransitions->apply($import, ImportEvent::ChangeLayout);
            $this->describe($import, $this->inspect(
                fn (string $path) => $this->workspace->fetch((string) $import->file_path, $path),
                $layout,
            ));
            $import->mapping = null;
            $import->match_on = null;
            $import->mode = null;
            $import->date_order = null;
            $import->startOver();
            $this->forgetRejections($import);
            $this->forgetExpectedWrites($import);
        });
    }

    /**
     * Queues a run that writes nothing and counts what an import would do.
     *
     * @throws ImportException If a job is working on the import, or it was already confirmed or cancelled.
     */
    public function check(Import $import, ImportCheckData $data): Import
    {
        return $this->withLockedImport($import, function (Import $import) use ($data): void {
            $this->importTransitions->apply($import, ImportEvent::Check);
            $import->mapping = $data->mapping;
            $import->match_on = $data->matchOn;
            $import->mode = $data->mode;
            $import->date_order = $data->dateOrder;
            $import->startOver();
            $this->forgetRejections($import);
            $this->forgetExpectedWrites($import);
            $this->queueRun($import);
        });
    }

    /**
     * Queues the import of a checked file. Every row is checked again as it is written, and refused
     * if it would write anything the check did not announce.
     *
     * @throws ImportException If the import is not checked, or its check found nothing to write.
     */
    public function confirm(Import $import): Import
    {
        return $this->withLockedImport($import, function (Import $import): void {
            $this->importTransitions->apply($import, ImportEvent::Confirm);
            $import->confirmed_at = now();
            $import->confirmed_by = $this->currentMemberRoleId();
            $import->startOver();
            $this->forgetRejections($import);
            $this->queueRun($import);
        });
    }

    /**
     * Goes on with an import that failed, from the last row settled.
     *
     * @throws ImportException If the import did not fail after its confirmation.
     */
    public function resume(Import $import): Import
    {
        return $this->withLockedImport($import, function (Import $import): void {
            $this->importTransitions->apply($import, ImportEvent::Resume);
            $import->failure = null;
            $this->queueRun($import);
        });
    }

    /**
     * Stops the import; rows already written stay.
     *
     * @throws ImportException If the import is over.
     */
    public function cancel(Import $import): Import
    {
        return $this->withLockedImport($import, function (Import $import): void {
            $this->importTransitions->apply($import, ImportEvent::Cancel);
            $import->cancelled_at = now();
            $import->cancelled_by = $this->currentMemberRoleId();
        });
    }

    /** @param Closure(Import): void $gesture */
    private function withLockedImport(Import $import, Closure $gesture): Import
    {
        return DB::transaction(function () use ($import, $gesture): Import {
            $locked = Import::query()
                ->where('organization_id', currentOrganizationId())
                ->whereKey($import->id)
                ->lockForUpdate()
                ->firstOrFail();
            $gesture($locked);
            $locked->save();

            return $locked;
        });
    }

    /**
     * @param  Closure(string): mixed  $fetch  Writes the file at the path it receives.
     *
     * @throws ImportException
     */
    private function inspect(Closure $fetch, LayoutData $layout): Inspection
    {
        try {
            return $this->workspace->temporary(function (string $directory) use ($fetch, $layout): Inspection {
                $fetch("{$directory}/source");

                return $this->fileInspector->inspect(SourceFile::open($directory, 'source'), $layout);
            });
        } catch (RunStopped $stopped) {
            throw ImportException::fileRefused($stopped->failure);
        }
    }

    private function describe(Import $import, Inspection $inspection): void
    {
        $import->layout = $inspection->layout->toArray();
        $import->sheets = $inspection->sheets;
        $import->columns = $inspection->columns;
        $import->preview = $inspection->preview;
    }

    private function queueRun(Import $import): void
    {
        $import->run++;
        $import->run_at = now();
        $import->run_by = $this->currentMemberRoleId();
        RunImport::dispatch($import->id, $import->run, App::getLocale());
    }

    private function forgetRejections(Import $import): void
    {
        Rejection::query()
            ->where('organization_id', $import->organization_id)
            ->where('import_id', $import->id)
            ->delete();
    }

    private function forgetExpectedWrites(Import $import): void
    {
        ExpectedWrite::query()
            ->where('organization_id', $import->organization_id)
            ->where('import_id', $import->id)
            ->delete();
    }

    private function displayName(UploadedFile $file): string
    {
        return Str::limit(basename(str_replace('\\', '/', mb_scrub($file->getClientOriginalName(), 'UTF-8'))), 250, '');
    }

    private function currentMemberRoleId(): ?string
    {
        $memberRoleId = authContext()->memberRole()?->getKey();

        return $memberRoleId === null ? null : (string) $memberRoleId;
    }
}
