<?php

declare(strict_types=1);

namespace Lahatre\Catalog\Http\Resources;

use Lahatre\ResponseSelection\ApiResource;
use Lahatre\ResponseSelection\ResourceDefinition;

class StockAdjustmentResource extends ApiResource
{
    protected static function define(ResourceDefinition $resource): void
    {
        $resource
            ->field('id')
            ->field('mode')
            ->field('reason')
            ->field('inventory_transaction_id')
            ->field('created_at')
            ->field('created_by')
            ->include('lines', StockAdjustmentLineResource::class);
    }
}
