<?php

declare(strict_types=1);

namespace Lahatre\ImportExport\Services;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\File as LocalFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Lahatre\ImportExport\Enums\ImportEvent;
use Lahatre\ImportExport\Enums\ImportStatus;
use Lahatre\ImportExport\Enums\RowOutcome;
use Lahatre\ImportExport\Enums\RunFailure;
use Lahatre\ImportExport\Models\ExpectedWrite;
use Lahatre\ImportExport\Models\Import;
use Lahatre\ImportExport\Models\Rejection;
use Lahatre\ImportExport\Registries\DatasetRegistry;
use Lahatre\ImportExport\Support\RowReader;
use Lahatre\ImportExport\Support\RunStopped;
use Lahatre\ImportExport\Support\Staging;
use Lahatre\ImportExport\ViewData\RowResult;
use RuntimeException;

/** Does the work of the jobs of an import, chunk after chunk, from the last row settled. */
final readonly class ImportRunner
{
    private const int KEYS_READ_AT_ONCE = 20_000;

    /** Of each kind: rows to create, rows to update. */
    private const int PREVIEW_ROWS = 50;

    private const int PREVIEW_CHARACTERS = 200;

    public function __construct(
        private DatasetRegistry $datasets,
        private DatasetAccess $datasetAccess,
        private MemberContext $memberContext,
        private ImportWorkspace $workspace,
        private ImportTransitions $importTransitions,
        private RejectionFileWriter $rejectionFileWriter,
    ) {}

    /**
     * Works until the run is over or the time of a job is spent.
     *
     * @param  int  $run  The run the job was queued for; the job does nothing once another one started.
     * @return bool Whether another job must go on.
     */
    public function run(string $importId, int $run): bool
    {
        $import = Import::query()->whereKey($importId)->first();

        if ($import === null || !$import->status->isRunning()) {
            $this->workspace->discard($importId);

            return false;
        }

        if ($import->run !== $run) {
            return false;
        }

        try {
            return $this->memberContext->run(
                $import->organization_id,
                $import->run_by,
                fn (): bool => $this->work($import),
            );
        } catch (RunStopped $stopped) {
            $this->fail($importId, $run, $stopped->failure);

            return false;
        }
    }

    public function fail(string $importId, int $run, RunFailure $failure): void
    {
        DB::transaction(function () use ($importId, $run, $failure): void {
            $import = $this->lockRunning($importId, $run);

            if ($import === null) {
                return;
            }

            $this->importTransitions->apply($import, ImportEvent::Fail);
            $import->failure = $failure;
            $import->save();
            $this->workspace->discard($import->id);
        });
    }

    /** @throws RunStopped */
    private function work(Import $import): bool
    {
        $startedAt = microtime(true);
        $seconds = (int) config('import-export.run.seconds');
        $this->assertStillAllowed($import);

        $importer = $this->datasets->importer($import->dataset);
        $staging = $this->workspace->staging($import);
        $this->measure($import, $staging);

        $reader = new RowReader($importer->definition(), $import);
        $this->noteKeys($reader, $staging);
        $processor = new ImportRowProcessor($importer, $reader, $import, writes: $import->status === ImportStatus::Importing);

        while (($rows = $staging->page($import->position, (int) config('import-export.run.page_size'), $reader->positions())) !== []) {
            foreach (array_chunk($rows, (int) config('import-export.run.chunk_size'), true) as $chunk) {
                $settled = $this->settleChunk($import, $processor, $chunk);

                if ($settled === null) {
                    $this->discardUnlessRunning($import);

                    return false;
                }

                $import = $settled;

                if (microtime(true) - $startedAt >= $seconds) {
                    return true;
                }
            }
        }

        // the reject file of a large import deserves the time of a whole job
        if ($import->rejected_count > 0 && microtime(true) - $startedAt >= $seconds / 2) {
            return true;
        }

        $this->finish($import, $staging);

        return false;
    }

    private function noteKeys(RowReader $reader, Staging $staging): void
    {
        $positions = $reader->keyPositions();
        $after = 0;

        while ($positions !== [] && ($rows = $staging->page($after, self::KEYS_READ_AT_ONCE, $positions)) !== []) {
            $reader->noteKeys($rows);
            $after = array_key_last($rows);
        }
    }

    /** @throws RunStopped If the member may no longer write these records. */
    private function assertStillAllowed(Import $import): void
    {
        try {
            $this->datasetAccess->authorizeImport($import->dataset, $import->mode);
        } catch (AuthorizationException) {
            throw new RunStopped(RunFailure::AccessRevoked);
        }
    }

    /** @throws RunStopped If the file has no row, or too many. */
    private function measure(Import $import, Staging $staging): void
    {
        if ($import->total_rows !== null) {
            return;
        }

        $measured = $staging->measure((int) config('import-export.limits.columns'));

        if ($measured['rows'] === 0) {
            throw new RunStopped(RunFailure::NoRows);
        }

        if ($measured['rows'] > (int) config('import-export.limits.rows')) {
            throw new RunStopped(RunFailure::TooManyRows);
        }

        if ($measured['is_too_wide']) {
            throw new RunStopped(RunFailure::TooManyColumns);
        }

        Import::query()->whereKey($import->id)->where('run', $import->run)->update(['total_rows' => $measured['rows']]);
        $import->total_rows = $measured['rows'];
    }

    /**
     * Settles the rows in one transaction with their rejections, the counters and the position reached:
     * after a crash the next job starts exactly where the last committed chunk ended.
     *
     * @param  array<int, array<int, string|null>>  $rows
     * @return Import|null Null when the import was cancelled, or another job settled these rows.
     */
    private function settleChunk(Import $import, ImportRowProcessor $processor, array $rows): ?Import
    {
        return DB::transaction(function () use ($import, $processor, $rows): ?Import {
            $locked = $this->lockRunning($import->id, $import->run);

            if ($locked === null || $locked->position !== $import->position) {
                return null;
            }

            $results = $processor->process($rows, $locked->status === ImportStatus::Importing ? $this->expectedChanges($locked, $rows) : []);
            $counts = array_count_values(array_map(fn (RowResult $result): string => $result->outcome->value, $results));

            foreach (RowOutcome::cases() as $outcome) {
                $locked->setAttribute("{$outcome->value}_count", $locked->getAttribute("{$outcome->value}_count") + ($counts[$outcome->value] ?? 0));
            }

            $this->keepRejections($locked, $results);

            if ($locked->status === ImportStatus::Checking) {
                $this->keepExpectedWrites($locked, $results);
                $this->keepPreview($locked, $results);
            }

            $locked->position = array_key_last($rows);
            $locked->save();

            return $locked;
        });
    }

    /** @param array<int, RowResult> $results */
    private function keepRejections(Import $import, array $results): void
    {
        $now = now();
        $rejections = [];

        foreach ($results as $number => $result) {
            if ($result->outcome === RowOutcome::Rejected) {
                $rejections[] = [
                    'id'              => (string) Str::uuid7(),
                    'organization_id' => $import->organization_id,
                    'import_id'       => $import->id,
                    'row_number'      => $number,
                    'errors'          => json_encode($result->errors, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    'created_at'      => $now,
                    'updated_at'      => $now,
                ];
            }
        }

        if ($rejections !== []) {
            Rejection::query()->insert($rejections);
        }
    }

    /**
     * @param  array<int, array<int, string|null>>  $rows
     * @return array<int, list<string>> By row number.
     */
    private function expectedChanges(Import $import, array $rows): array
    {
        return ExpectedWrite::query()
            ->where('organization_id', $import->organization_id)
            ->where('import_id', $import->id)
            ->whereBetween('row_number', [array_key_first($rows), array_key_last($rows)])
            ->pluck('changes', 'row_number')
            ->all();
    }

    /** @param array<int, RowResult> $results */
    private function keepExpectedWrites(Import $import, array $results): void
    {
        $now = now();
        $expected = [];

        foreach ($results as $number => $result) {
            if ($result->changes !== []) {
                $expected[] = [
                    'id'              => (string) Str::uuid7(),
                    'organization_id' => $import->organization_id,
                    'import_id'       => $import->id,
                    'row_number'      => $number,
                    'changes'         => json_encode($result->fingerprints(), JSON_THROW_ON_ERROR),
                    'created_at'      => $now,
                    'updated_at'      => $now,
                ];
            }
        }

        if ($expected !== []) {
            ExpectedWrite::query()->insert($expected);
        }
    }

    /**
     * What the first rows would write: enough to see a wrong mapping, or a customer about to be created twice.
     *
     * @param  array<int, RowResult>  $results
     */
    private function keepPreview(Import $import, array $results): void
    {
        $preview = $import->result_preview ?? [];
        $kept = array_count_values(array_column($preview, 'outcome'));

        foreach ($results as $number => $result) {
            $outcome = $result->outcome->value;

            if ($result->changes === [] || ($kept[$outcome] ?? 0) >= self::PREVIEW_ROWS) {
                continue;
            }

            $kept[$outcome] = ($kept[$outcome] ?? 0) + 1;
            $preview[] = [
                'row_number' => $number,
                'outcome'    => $outcome,
                'record'     => $result->record,
                'changes'    => array_map(fn (array $change): array => [
                    'field' => $change['field'],
                    'from'  => $this->shortened($change['from']),
                    'to'    => $this->shortened($change['to']),
                ], $result->changes),
            ];
        }

        $import->result_preview = $preview;
    }

    private function shortened(string|bool|null $value): string|bool|null
    {
        return is_string($value) ? Str::limit($value, self::PREVIEW_CHARACTERS) : $value;
    }

    private function finish(Import $import, Staging $staging): void
    {
        $rejectionsPath = $import->rejected_count > 0 ? $this->storeRejectionFile($import, $staging) : null;

        DB::transaction(function () use ($import, $rejectionsPath): void {
            $locked = $this->lockRunning($import->id, $import->run);

            if ($locked === null) {
                return;
            }

            $this->importTransitions->apply($locked, ImportEvent::Finish);
            $locked->rejections_path = $rejectionsPath;

            if ($locked->status !== ImportStatus::Checked) {
                $locked->completed_at = now();
                ExpectedWrite::query()
                    ->where('organization_id', $locked->organization_id)
                    ->where('import_id', $locked->id)
                    ->delete();
            }

            $locked->save();
        });

        $this->workspace->discard($import->id);
    }

    private function storeRejectionFile(Import $import, Staging $staging): string
    {
        return $this->workspace->temporary(function (string $directory) use ($import, $staging): string {
            $name = "rejections-{$import->run}.{$import->format->value}";
            $this->rejectionFileWriter->write($import, $this->datasets->importer($import->dataset)->definition(), $staging, $directory, $name);
            $path = Storage::disk((string) config('import-export.disk'))
                ->putFileAs(dirname((string) $import->file_path), new LocalFile("{$directory}/{$name}"), $name);

            return $path !== false ? $path : throw new RuntimeException('The reject file cannot be stored.');
        });
    }

    /** The files of a cancelled import go; those another job is reading stay. */
    private function discardUnlessRunning(Import $import): void
    {
        $status = Import::query()->whereKey($import->id)->first(['id', 'status'])?->status;

        if ($status === null || !$status->isRunning()) {
            $this->workspace->discard($import->id);
        }
    }

    private function lockRunning(string $importId, int $run): ?Import
    {
        return Import::query()
            ->whereKey($importId)
            ->where('run', $run)
            ->whereIn('status', [ImportStatus::Checking, ImportStatus::Importing])
            ->lockForUpdate()
            ->first();
    }
}
