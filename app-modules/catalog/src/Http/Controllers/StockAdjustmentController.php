<?php

declare(strict_types=1);

namespace Lahatre\Catalog\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;
use Lahatre\Catalog\Data\StockAdjustmentData;
use Lahatre\Catalog\Data\StockAdjustmentFilterData;
use Lahatre\Catalog\Http\Requests\StockAdjustmentFilterRequest;
use Lahatre\Catalog\Http\Requests\StockAdjustmentRequest;
use Lahatre\Catalog\Http\Resources\StockAdjustmentResource;
use Lahatre\Catalog\Models\StockAdjustment;
use Lahatre\Catalog\Services\StockAdjustmentService;
use Lahatre\ResponseSelection\ApiResponse;
use Symfony\Component\HttpFoundation\Response;

final readonly class StockAdjustmentController
{
    public function __construct(
        private StockAdjustmentService $stockAdjustmentService,
    ) {}

    public function index(StockAdjustmentFilterRequest $request): JsonResponse|Response
    {
        Gate::authorize('list', StockAdjustment::class);
        $adjustments = $this->stockAdjustmentService->paginate(StockAdjustmentFilterData::fromArray($request->validated()));

        return ApiResponse::cursorPage($adjustments, StockAdjustmentResource::class);
    }

    public function store(StockAdjustmentRequest $request): JsonResponse|Response
    {
        Gate::authorize('create', StockAdjustment::class);
        $adjustment = $this->stockAdjustmentService->create(StockAdjustmentData::fromArray($request->validated()));

        return ApiResponse::item($adjustment, StockAdjustmentResource::class, 201);
    }

    public function show(StockAdjustment $stockAdjustment): JsonResponse|Response
    {
        Gate::authorize('retrieve', $stockAdjustment);

        return ApiResponse::item($this->stockAdjustmentService->retrieve($stockAdjustment), StockAdjustmentResource::class);
    }
}
