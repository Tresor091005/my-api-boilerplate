<?php

declare(strict_types=1);

namespace Lahatre\ImportExport\Services;

use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
use Lahatre\ImportExport\Data\ExportCreateData;
use Lahatre\ImportExport\Data\ExportFilterData;
use Lahatre\ImportExport\Jobs\RunExport;
use Lahatre\ImportExport\Models\Export;
use Lahatre\ImportExport\Registries\DatasetRegistry;

final readonly class ExportService
{
    public function __construct(
        private DatasetRegistry $datasets,
        private DatasetAccess $datasetAccess,
    ) {}

    /** @return CursorPaginator<int, Export> */
    public function paginate(ExportFilterData $filters): CursorPaginator
    {
        $query = Export::query()
            ->where('organization_id', currentOrganizationId())
            ->whereIn('dataset', $this->datasetAccess->visibleExports())
            ->when($filters->dataset, fn (Builder $query, string $dataset): Builder => $query->where('dataset', $dataset))
            ->when($filters->status, fn (Builder $query, string $status): Builder => $query->where('status', $status));

        return stableCursorPaginate($query, $filters);
    }

    public function create(ExportCreateData $data): Export
    {
        $memberRoleId = authContext()->memberRole()?->getKey();

        return DB::transaction(function () use ($data, $memberRoleId): Export {
            $export = Export::query()->create([
                'organization_id' => currentOrganizationId(),
                'dataset'         => $data->dataset,
                'format'          => $data->format,
                'delimiter'       => $data->delimiter,
                'columns'         => $data->columns ?? array_keys($this->datasets->exporter($data->dataset)->definition()->columns),
                'filters'         => $data->filters,
                'created_by'      => $memberRoleId === null ? null : (string) $memberRoleId,
            ]);
            RunExport::dispatch($export->id, App::getLocale());

            return $export;
        });
    }
}
