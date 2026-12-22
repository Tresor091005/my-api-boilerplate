<?php

declare(strict_types=1);

namespace Lahatre\ImportExport\Services;

use Lahatre\ImportExport\Registries\DatasetRegistry;
use Lahatre\ImportExport\ViewData\Dataset;

final readonly class DatasetService
{
    public function __construct(
        private DatasetRegistry $datasets,
        private DatasetAccess $datasetAccess,
    ) {}

    /** @return list<Dataset> Datasets the current member may import or export. */
    public function available(): array
    {
        $importable = $this->datasetAccess->mayAskForImports() ? $this->datasets->importable() : [];
        $exportable = $this->datasetAccess->mayAskForExports() ? $this->datasetAccess->visibleExports() : [];
        $available = [];

        foreach (array_unique([...$importable, ...$exportable]) as $key) {
            $modes = in_array($key, $importable, true) ? $this->datasetAccess->importModes($key) : [];
            $isExportable = in_array($key, $exportable, true);

            if ($modes !== [] || $isExportable) {
                $available[] = new Dataset(
                    key: $key,
                    import: $modes === [] ? null : $this->datasets->importer($key)->definition(),
                    importModes: $modes,
                    export: $isExportable ? $this->datasets->exporter($key)->definition() : null,
                );
            }
        }

        return $available;
    }
}
