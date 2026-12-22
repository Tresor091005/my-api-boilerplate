<?php

declare(strict_types=1);

namespace Lahatre\Sale\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;
use Lahatre\ResponseSelection\ApiResponse;
use Lahatre\Sale\Data\FulfillmentCompletionData;
use Lahatre\Sale\Data\FulfillmentData;
use Lahatre\Sale\Http\Requests\FulfillmentCancelRequest;
use Lahatre\Sale\Http\Requests\FulfillmentCompleteRequest;
use Lahatre\Sale\Http\Requests\FulfillmentRequest;
use Lahatre\Sale\Http\Resources\FulfillmentResource;
use Lahatre\Sale\Models\Fulfillment;
use Lahatre\Sale\Models\Sale;
use Lahatre\Sale\Services\FulfillmentService;
use Symfony\Component\HttpFoundation\Response;

/** Fulfillments of a sale, authorized on the sale. */
final readonly class FulfillmentController
{
    public function __construct(private FulfillmentService $fulfillmentService) {}

    public function index(Sale $sale): JsonResponse|Response
    {
        Gate::authorize('retrieve', $sale);

        return ApiResponse::list($this->fulfillmentService->list($sale), FulfillmentResource::class);
    }

    public function store(FulfillmentRequest $request, Sale $sale): JsonResponse|Response
    {
        Gate::authorize('createFulfillment', $sale);
        $fulfillment = $this->fulfillmentService->create($sale, FulfillmentData::fromArray($request->validated()));

        return ApiResponse::item($fulfillment, FulfillmentResource::class, 201);
    }

    public function show(Sale $sale, Fulfillment $fulfillment): JsonResponse|Response
    {
        Gate::authorize('retrieve', $sale);

        return ApiResponse::item($fulfillment, FulfillmentResource::class);
    }

    public function update(FulfillmentRequest $request, Sale $sale, Fulfillment $fulfillment): JsonResponse|Response
    {
        Gate::authorize('updateFulfillment', $sale);
        $fulfillment = $this->fulfillmentService->replace($sale, $fulfillment, FulfillmentData::fromArray($request->validated()));

        return ApiResponse::item($fulfillment, FulfillmentResource::class);
    }

    public function destroy(Sale $sale, Fulfillment $fulfillment): JsonResponse|Response
    {
        Gate::authorize('deleteFulfillment', $sale);
        $this->fulfillmentService->delete($sale, $fulfillment);

        return ApiResponse::noContent();
    }

    public function ready(Sale $sale, Fulfillment $fulfillment): JsonResponse|Response
    {
        Gate::authorize('prepareFulfillment', $sale);
        $fulfillment = $this->fulfillmentService->ready($sale, $fulfillment);

        return ApiResponse::item($fulfillment, FulfillmentResource::class);
    }

    public function unready(Sale $sale, Fulfillment $fulfillment): JsonResponse|Response
    {
        Gate::authorize('prepareFulfillment', $sale);
        $fulfillment = $this->fulfillmentService->unready($sale, $fulfillment);

        return ApiResponse::item($fulfillment, FulfillmentResource::class);
    }

    public function complete(FulfillmentCompleteRequest $request, Sale $sale, Fulfillment $fulfillment): JsonResponse|Response
    {
        Gate::authorize('completeFulfillment', $sale);
        $fulfillment = $this->fulfillmentService->complete($sale, $fulfillment, FulfillmentCompletionData::fromArray($request->validated()));

        return ApiResponse::item($fulfillment, FulfillmentResource::class);
    }

    public function cancel(FulfillmentCancelRequest $request, Sale $sale, Fulfillment $fulfillment): JsonResponse|Response
    {
        Gate::authorize('cancelFulfillment', $sale);
        $fulfillment = $this->fulfillmentService->cancel($sale, $fulfillment, (string) $request->validated('reason'));

        return ApiResponse::item($fulfillment, FulfillmentResource::class);
    }
}
