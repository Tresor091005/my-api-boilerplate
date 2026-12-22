<?php

declare(strict_types=1);

namespace Lahatre\ImportExport\Data;

use Lahatre\ImportExport\Enums\FieldType;

final readonly class ExportColumn
{
    public function __construct(
        public string $name,
        public string $label,
        public FieldType $type = FieldType::Text,
    ) {}
}
