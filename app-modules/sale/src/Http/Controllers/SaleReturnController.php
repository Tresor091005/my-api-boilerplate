<?php

declare(strict_types=1);

namespace Lahatre\Sale\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;
use Lahatre\ResponseSelection\ApiResponse;
use Lahatre\Sale\Data\SaleReturnData;
use Lahatre\Sale\Http\Requests\SaleReturnCancelRequest;
use Lahatre\Sale\Http\Requests\SaleReturnRequest;
use Lahatre\Sale\Http\Resources\SaleReturnResource;
use Lahatre\Sale\Models\Sale;
use Lahatre\Sale\Models\SaleReturn;
use Lahatre\Sale\Services\SaleReturnService;
use Symfony\Component\HttpFoundation\Response;

/** Returns of a sale, authorized on the sale. */
final readonly class SaleReturnController
{
    public function __construct(private SaleReturnService $saleReturnService) {}

    public function index(Sale $sale): JsonResponse|Response
    {
        Gate::authorize('retrieve', $sale);

        return ApiResponse::list($this->saleReturnService->list($sale), SaleReturnResource::class);
    }

    public function store(SaleReturnRequest $request, Sale $sale): JsonResponse|Response
    {
        Gate::authorize('createReturn', $sale);
        $return = $this->saleReturnService->create($sale, SaleReturnData::fromArray($request->validated()));

        return ApiResponse::item($return, SaleReturnResource::class, 201);
    }

    public function show(Sale $sale, SaleReturn $return): JsonResponse|Response
    {
        Gate::authorize('retrieve', $sale);

        return ApiResponse::item($return, SaleReturnResource::class);
    }

    public function update(SaleReturnRequest $request, Sale $sale, SaleReturn $return): JsonResponse|Response
    {
        Gate::authorize('updateReturn', $sale);
        $return = $this->saleReturnService->replace($sale, $return, SaleReturnData::fromArray($request->validated()));

        return ApiResponse::item($return, SaleReturnResource::class);
    }

    public function destroy(Sale $sale, SaleReturn $return): JsonResponse|Response
    {
        Gate::authorize('deleteReturn', $sale);
        $this->saleReturnService->delete($sale, $return);

        return ApiResponse::noContent();
    }

    public function complete(Sale $sale, SaleReturn $return): JsonResponse|Response
    {
        Gate::authorize('completeReturn', $sale);
        $return = $this->saleReturnService->complete($sale, $return);

        return ApiResponse::item($return, SaleReturnResource::class);
    }

    public function cancel(SaleReturnCancelRequest $request, Sale $sale, SaleReturn $return): JsonResponse|Response
    {
        Gate::authorize('cancelReturn', $sale);
        $return = $this->saleReturnService->cancel($sale, $return, (string) $request->validated('reason'));

        return ApiResponse::item($return, SaleReturnResource::class);
    }
}
