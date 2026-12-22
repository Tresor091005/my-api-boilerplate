<?php

declare(strict_types=1);

namespace Lahatre\ImportExport\Enums;

enum FileFormat: string
{
    case Csv = 'csv';
    case Xlsx = 'xlsx';

    public function mimeType(): string
    {
        return match ($this) {
            self::Csv  => 'text/csv; charset=UTF-8',
            self::Xlsx => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        };
    }
}
