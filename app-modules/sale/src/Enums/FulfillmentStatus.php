<?php

declare(strict_types=1);

namespace Lahatre\Sale\Enums;

enum FulfillmentStatus: string
{
    case Draft = 'draft';
    case Ready = 'ready';
    case Completed = 'completed';
    case Cancelled = 'cancelled';
}
