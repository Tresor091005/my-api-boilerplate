<?php

declare(strict_types=1);

namespace Lahatre\ImportExport\Enums;

enum FieldType: string
{
    case Text = 'text';
    case Phone = 'phone';
    case Boolean = 'boolean';
    case Date = 'date';

    /** Whether several columns can be put together, such as a first name and a last name. */
    public function joinsColumns(): bool
    {
        return $this === self::Text || $this === self::Phone;
    }
}
