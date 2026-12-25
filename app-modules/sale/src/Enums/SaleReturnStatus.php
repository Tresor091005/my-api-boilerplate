<?php

declare(strict_types=1);

namespace Lahatre\Sale\Enums;

enum SaleReturnStatus: string
{
    case Draft = 'draft';
    case Completed = 'completed';
    case Cancelled = 'cancelled';
}
