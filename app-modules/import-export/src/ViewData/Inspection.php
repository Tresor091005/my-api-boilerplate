<?php

declare(strict_types=1);

namespace Lahatre\ImportExport\ViewData;

use Lahatre\ImportExport\Data\LayoutData;
use Lahatre\ImportExport\Enums\FileFormat;

/** What the first rows of a file show. */
final readonly class Inspection
{
    /**
     * @param  LayoutData  $layout  With nothing left to find.
     * @param  list<string>  $sheets
     * @param  list<array{position: int, name: string}>  $columns
     * @param  list<array{row: int, cells: list<string|null>}>  $preview
     */
    public function __construct(
        public FileFormat $format,
        public LayoutData $layout,
        public array $sheets,
        public array $columns,
        public array $preview,
    ) {}
}
