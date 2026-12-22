<?php

declare(strict_types=1);

namespace Lahatre\ImportExport\Enums;

enum RowOutcome: string
{
    case Created = 'created';
    case Updated = 'updated';
    case Unchanged = 'unchanged';
    case Skipped = 'skipped';
    case Rejected = 'rejected';
}
