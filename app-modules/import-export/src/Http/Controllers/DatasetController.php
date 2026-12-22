<?php

declare(strict_types=1);

namespace Lahatre\ImportExport\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Lahatre\ImportExport\Http\Resources\DatasetResource;
use Lahatre\ImportExport\Services\DatasetService;

final readonly class DatasetController
{
    public function __construct(private DatasetService $datasetService) {}

    /** Every member may call it; it lists only what they may import or export. */
    public function index(): JsonResponse
    {
        return DatasetResource::collection($this->datasetService->available())->response();
    }
}
