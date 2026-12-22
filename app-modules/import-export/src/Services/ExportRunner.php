<?php

declare(strict_types=1);

namespace Lahatre\ImportExport\Services;

use Generator;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\File as LocalFile;
use Illuminate\Support\Facades\Storage;
use Lahatre\ImportExport\Contracts\ExporterInterface;
use Lahatre\ImportExport\Data\ExportColumn;
use Lahatre\ImportExport\Enums\Delimiter;
use Lahatre\ImportExport\Enums\ExportStatus;
use Lahatre\ImportExport\Enums\RunFailure;
use Lahatre\ImportExport\Models\Export;
use Lahatre\ImportExport\Registries\DatasetRegistry;
use Lahatre\ImportExport\Support\RunStopped;
use Lahatre\ImportExport\Support\TableWriter;
use RuntimeException;

final readonly class ExportRunner
{
    private const int RECORDS_READ_AT_ONCE = 1_000;

    public function __construct(
        private DatasetRegistry $datasets,
        private DatasetAccess $datasetAccess,
        private MemberContext $memberContext,
        private ImportWorkspace $workspace,
        private TableWriter $tableWriter,
    ) {}

    /** An export only reads, so a second attempt starts from the beginning. */
    public function run(string $exportId): void
    {
        $export = Export::query()->whereKey($exportId)->where('status', ExportStatus::Pending)->first();

        if ($export === null) {
            return;
        }

        try {
            $this->memberContext->run($export->organization_id, $export->created_by, function () use ($export): void {
                try {
                    $this->datasetAccess->authorizeExport($export->dataset);
                } catch (AuthorizationException) {
                    throw new RunStopped(RunFailure::AccessRevoked);
                }

                $this->produce($export);
            });
        } catch (RunStopped $stopped) {
            $this->fail($exportId, $stopped->failure);
        }
    }

    public function fail(string $exportId, RunFailure $failure): void
    {
        Export::query()
            ->whereKey($exportId)
            ->where('status', ExportStatus::Pending)
            ->update(['status' => ExportStatus::Failed, 'failure' => $failure]);
    }

    /** @throws RunStopped */
    private function produce(Export $export): void
    {
        $exporter = $this->datasets->exporter($export->dataset);
        $definition = $exporter->definition();
        $columns = array_map(fn (string $name): ExportColumn => $definition->columns[$name], $export->columns);

        $this->workspace->temporary(function (string $directory) use ($export, $exporter, $columns): void {
            $name = "export.{$export->format->value}";
            $count = $this->tableWriter->write($directory, $name, $export->format, $export->delimiter ?? Delimiter::Semicolon, $columns, $this->rows($export, $exporter));
            $path = Storage::disk((string) config('import-export.disk'))->putFileAs(
                "organizations/{$export->organization_id}/import-export/exports/{$export->id}",
                new LocalFile("{$directory}/{$name}"),
                $name,
            );

            $export->status = ExportStatus::Completed;
            $export->row_count = $count;
            $export->size = (int) filesize("{$directory}/{$name}");
            $export->file_path = $path !== false ? $path : throw new RuntimeException('The export cannot be stored.');
            $export->completed_at = now();
            $export->save();
        });
    }

    /** @return Generator<int, list<mixed>> */
    private function rows(Export $export, ExporterInterface $exporter): Generator
    {
        foreach ($exporter->query($export->filters)->lazyById(self::RECORDS_READ_AT_ONCE) as $record) {
            $values = $exporter->row($record);

            yield array_map(fn (string $column): mixed => $values[$column] ?? null, $export->columns);
        }
    }
}
