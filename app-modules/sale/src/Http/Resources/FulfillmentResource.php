<?php

declare(strict_types=1);

namespace Lahatre\Sale\Http\Resources;

use Lahatre\ResponseSelection\ApiResource;
use Lahatre\ResponseSelection\ResourceDefinition;

class FulfillmentResource extends ApiResource
{
    protected static function define(ResourceDefinition $resource): void
    {
        $resource
            ->field('id')
            ->field('sale_id')
            ->field('number')
            ->field('status')
            ->field('ready_at')
            ->field('ready_by')
            ->field('completed_at')
            ->field('completed_by')
            ->field('cancelled_at')
            ->field('cancelled_by')
            ->field('cancellation_reason')
            ->field('loss_reason')
            ->field('created_by')
            ->field('created_at')
            ->field('updated_at')
            // a fulfillment holds at most 250 lines, all rendered
            ->include('lines', FulfillmentLineResource::class, limit: 250);
    }
}
