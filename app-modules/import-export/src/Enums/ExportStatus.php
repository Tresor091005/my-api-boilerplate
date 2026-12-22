<?php

declare(strict_types=1);

namespace Lahatre\ImportExport\Enums;

enum ExportStatus: string
{
    case Pending = 'pending';
    case Completed = 'completed';
    case Failed = 'failed';
}
