<?php

declare(strict_types=1);

namespace Lahatre\ImportExport\Data;

final readonly class ImportTransitionContext
{
    public function __construct(
        public bool $isConfirmed,
        public bool $hasRowsToWrite,
        public bool $hasRejections,
    ) {}
}
