<?php

declare(strict_types=1);

namespace Lahatre\Inventory\Enums;

/** What a part of a lot's cost is, whatever the country or the module that wrote it. */
enum CostFamily: string
{
    case Base = 'base';
    case Charge = 'charge';
    case NonRecoverableTax = 'non_recoverable_tax';
    case RecoverableTax = 'recoverable_tax';

    /** A recoverable tax is deducted or given back: it is kept for information, never counted. */
    public function isCounted(): bool
    {
        return $this !== self::RecoverableTax;
    }
}
