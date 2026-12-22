<?php

declare(strict_types=1);

namespace Lahatre\ImportExport\Support;

use Lahatre\ImportExport\Enums\RunFailure;
use RuntimeException;

/** Ends a job for a reason retrying cannot change. */
final class RunStopped extends RuntimeException
{
    public function __construct(public readonly RunFailure $failure)
    {
        parent::__construct($failure->value);
    }
}
