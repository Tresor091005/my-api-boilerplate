<?php

declare(strict_types=1);

namespace Lahatre\ImportExport\Enums;

enum ImportStatus: string
{
    case Draft = 'draft';
    case Checking = 'checking';
    case Checked = 'checked';
    case Importing = 'importing';
    case Completed = 'completed';
    case CompletedWithErrors = 'completed_with_errors';
    case Failed = 'failed';
    case Cancelled = 'cancelled';

    /** Whether a job is working on the import. */
    public function isRunning(): bool
    {
        return $this === self::Checking || $this === self::Importing;
    }
}
