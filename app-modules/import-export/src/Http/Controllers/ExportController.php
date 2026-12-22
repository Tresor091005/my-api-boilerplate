<?php

declare(strict_types=1);

namespace Lahatre\ImportExport\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Lahatre\ImportExport\Data\ExportCreateData;
use Lahatre\ImportExport\Data\ExportFilterData;
use Lahatre\ImportExport\Exceptions\ExportException;
use Lahatre\ImportExport\Http\Requests\ExportCreateRequest;
use Lahatre\ImportExport\Http\Requests\ExportFilterRequest;
use Lahatre\ImportExport\Http\Resources\ExportResource;
use Lahatre\ImportExport\Models\Export;
use Lahatre\ImportExport\Services\DatasetAccess;
use Lahatre\ImportExport\Services\ExportService;
use Lahatre\ResponseSelection\ApiResponse;
use Symfony\Component\HttpFoundation\Response;

final readonly class ExportController
{
    public function __construct(
        private ExportService $exportService,
        private DatasetAccess $datasetAccess,
    ) {}

    public function index(ExportFilterRequest $request): JsonResponse|Response
    {
        Gate::authorize('list', Export::class);
        $response = $this->exportService->paginate(ExportFilterData::fromArray($request->validated()));

        return ApiResponse::cursorPage($response, ExportResource::class);
    }

    public function store(ExportCreateRequest $request): JsonResponse|Response
    {
        Gate::authorize('create', Export::class);
        $data = ExportCreateData::fromArray($request->validated());
        $this->datasetAccess->authorizeExport($data->dataset);
        $response = $this->exportService->create($data);

        return ApiResponse::item($response, ExportResource::class, 201);
    }

    public function show(Export $export): JsonResponse|Response
    {
        $this->authorizeReading($export);

        return ApiResponse::item($export, ExportResource::class);
    }

    /** @throws ExportException If the export is not completed, or its file was purged. */
    public function file(Export $export): Response
    {
        $this->authorizeReading($export);

        if ($export->file_path === null) {
            throw ExportException::fileUnavailable($export->status->value);
        }

        return Storage::disk((string) config('import-export.disk'))->download(
            $export->file_path,
            "{$export->dataset}-{$export->created_at?->toDateString()}.{$export->format->value}",
            ['Content-Type' => $export->format->mimeType(), 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff'],
        );
    }

    private function authorizeReading(Export $export): void
    {
        Gate::authorize('retrieve', $export);
        $this->datasetAccess->authorizeExport($export->dataset);
    }
}
