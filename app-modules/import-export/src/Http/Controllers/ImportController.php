<?php

declare(strict_types=1);

namespace Lahatre\ImportExport\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Lahatre\ImportExport\Data\ImportCheckData;
use Lahatre\ImportExport\Data\ImportFilterData;
use Lahatre\ImportExport\Data\ImportUploadData;
use Lahatre\ImportExport\Data\LayoutData;
use Lahatre\ImportExport\Data\RejectionFilterData;
use Lahatre\ImportExport\Exceptions\ImportException;
use Lahatre\ImportExport\Http\Requests\ImportCheckRequest;
use Lahatre\ImportExport\Http\Requests\ImportFilterRequest;
use Lahatre\ImportExport\Http\Requests\ImportLayoutRequest;
use Lahatre\ImportExport\Http\Requests\ImportUploadRequest;
use Lahatre\ImportExport\Http\Requests\ImportWordsRequest;
use Lahatre\ImportExport\Http\Requests\RejectionFilterRequest;
use Lahatre\ImportExport\Http\Resources\ImportResource;
use Lahatre\ImportExport\Http\Resources\RejectionResource;
use Lahatre\ImportExport\Models\Import;
use Lahatre\ImportExport\Services\DatasetAccess;
use Lahatre\ImportExport\Services\ImportService;
use Lahatre\ImportExport\Services\MappingAssistant;
use Lahatre\ResponseSelection\ApiResponse;
use Symfony\Component\HttpFoundation\Response;

final readonly class ImportController
{
    public function __construct(
        private ImportService $importService,
        private MappingAssistant $mappingAssistant,
        private DatasetAccess $datasetAccess,
    ) {}

    public function index(ImportFilterRequest $request): JsonResponse|Response
    {
        Gate::authorize('list', Import::class);
        $response = $this->importService->paginate(ImportFilterData::fromArray($request->validated()));

        return ApiResponse::cursorPage($response, ImportResource::class);
    }

    public function store(ImportUploadRequest $request): JsonResponse|Response
    {
        Gate::authorize('create', Import::class);
        $data = ImportUploadData::fromArray($request->validated());
        $this->datasetAccess->authorizeImport($data->dataset);
        $response = $this->importService->upload($data);

        return ApiResponse::item($response, ImportResource::class, 201);
    }

    public function show(Import $import): JsonResponse|Response
    {
        $this->authorizeReading($import);

        return ApiResponse::item($import, ImportResource::class);
    }

    public function updateLayout(ImportLayoutRequest $request, Import $import): JsonResponse|Response
    {
        $this->authorizeGesture($import);
        $response = $this->importService->changeLayout($import, LayoutData::fromArray($request->validated()));

        return ApiResponse::item($response, ImportResource::class);
    }

    /** How to read the file, as far as an earlier import or the headers tell. */
    public function suggestion(Import $import): JsonResponse
    {
        $this->authorizeGesture($import);

        return response()->json(['data' => $this->mappingAssistant->suggestion($import)->toArray()]);
    }

    /** The different texts of a column, and whether each is understood as yes or no. */
    public function words(ImportWordsRequest $request, Import $import): JsonResponse
    {
        $this->authorizeGesture($import);
        $response = $this->mappingAssistant->words($import, $request->string('field')->value(), $request->integer('column'));

        return response()->json(['data' => $response->toArray()]);
    }

    public function check(ImportCheckRequest $request, Import $import): JsonResponse|Response
    {
        $data = ImportCheckData::fromArray($request->validated());
        Gate::authorize('update', $import);
        $this->datasetAccess->authorizeImport($import->dataset, $data->mode);
        $response = $this->importService->check($import, $data);

        return ApiResponse::item($response, ImportResource::class);
    }

    public function confirm(Import $import): JsonResponse|Response
    {
        $this->authorizeGesture($import);
        $response = $this->importService->confirm($import);

        return ApiResponse::item($response, ImportResource::class);
    }

    public function resume(Import $import): JsonResponse|Response
    {
        $this->authorizeGesture($import);
        $response = $this->importService->resume($import);

        return ApiResponse::item($response, ImportResource::class);
    }

    public function cancel(Import $import): JsonResponse|Response
    {
        $this->authorizeGesture($import);
        $response = $this->importService->cancel($import);

        return ApiResponse::item($response, ImportResource::class);
    }

    public function rejections(RejectionFilterRequest $request, Import $import): JsonResponse|Response
    {
        $this->authorizeReading($import);
        $response = $this->importService->paginateRejections($import, RejectionFilterData::fromArray($request->validated()));

        return ApiResponse::cursorPage($response, RejectionResource::class);
    }

    /** @throws ImportException If no row was rejected, or the file was purged. */
    public function rejectionFile(Import $import): Response
    {
        $this->authorizeReading($import);

        if ($import->rejections_path === null) {
            throw ImportException::rejectionFileUnavailable();
        }

        return Storage::disk((string) config('import-export.disk'))->download(
            $import->rejections_path,
            pathinfo($import->original_name, PATHINFO_FILENAME)."-rejections.{$import->format->value}",
            ['Content-Type' => $import->format->mimeType(), 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff'],
        );
    }

    private function authorizeReading(Import $import): void
    {
        Gate::authorize('retrieve', $import);
        $this->datasetAccess->authorizeReadingImport($import->dataset);
    }

    private function authorizeGesture(Import $import): void
    {
        Gate::authorize('update', $import);
        $this->datasetAccess->authorizeImport($import->dataset, $import->mode);
    }
}
