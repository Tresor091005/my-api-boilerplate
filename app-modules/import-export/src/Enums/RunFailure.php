<?php

declare(strict_types=1);

namespace Lahatre\ImportExport\Enums;

/** Why an import or an export stopped as a whole. */
enum RunFailure: string
{
    case UnreadableFile = 'unreadable_file';
    case NoRows = 'no_rows';
    case TooManyRows = 'too_many_rows';
    case TooManyColumns = 'too_many_columns';
    case AccessRevoked = 'access_revoked';
    case Unexpected = 'unexpected';
}
