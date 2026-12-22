<?php

declare(strict_types=1);

namespace Lahatre\ImportExport\ViewData;

use Lahatre\ImportExport\Data\ExportDefinition;
use Lahatre\ImportExport\Data\ImportDefinition;
use Lahatre\ImportExport\Enums\ImportMode;

/** What the current member may do with one kind of data. */
final readonly class Dataset
{
    /**
     * @param  ImportDefinition|null  $import  Null when the member cannot import it.
     * @param  list<ImportMode>  $importModes
     * @param  ExportDefinition|null  $export  Null when the member cannot export it.
     */
    public function __construct(
        public string $key,
        public ?ImportDefinition $import,
        public array $importModes,
        public ?ExportDefinition $export,
    ) {}
}
