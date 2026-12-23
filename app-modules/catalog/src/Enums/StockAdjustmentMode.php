<?php

declare(strict_types=1);

namespace Lahatre\Catalog\Enums;

/**
 * How every line of an adjustment says its quantity.
 */
enum StockAdjustmentMode: string
{
    /** How many there are. */
    case Absolute = 'absolute';

    /** How many more, or fewer when negative. */
    case Relative = 'relative';
}
