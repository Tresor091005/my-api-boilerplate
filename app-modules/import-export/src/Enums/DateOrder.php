<?php

declare(strict_types=1);

namespace Lahatre\ImportExport\Enums;

/** How a date such as 03/04/2026 reads; `YYYY-MM-DD` is always understood. */
enum DateOrder: string
{
    case DayFirst = 'dmy';
    case MonthFirst = 'mdy';
}
