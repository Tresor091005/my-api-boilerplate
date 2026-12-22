<?php

declare(strict_types=1);

namespace Lahatre\ImportExport\Registries;

use Lahatre\ImportExport\Contracts\ExporterInterface;
use Lahatre\ImportExport\Contracts\ImporterInterface;
use Lahatre\ImportExport\Exceptions\DatasetException;

/** Each module registers its importers and exporters from its provider `boot()`, under a key of its own choice. */
final class DatasetRegistry
{
    /** @var array<string, class-string<ImporterInterface>> */
    private array $importers = [];

    /** @var array<string, class-string<ExporterInterface>> */
    private array $exporters = [];

    /**
     * @param  class-string<ImporterInterface>  $importer
     *
     * @throws DatasetException If another importer has the key.
     */
    public function registerImporter(string $key, string $importer): void
    {
        if (isset($this->importers[$key])) {
            throw DatasetException::alreadyRegistered($key);
        }

        $this->importers[$key] = $importer;
    }

    /**
     * @param  class-string<ExporterInterface>  $exporter
     *
     * @throws DatasetException If another exporter has the key.
     */
    public function registerExporter(string $key, string $exporter): void
    {
        if (isset($this->exporters[$key])) {
            throw DatasetException::alreadyRegistered($key);
        }

        $this->exporters[$key] = $exporter;
    }

    /** @return list<string> */
    public function importable(): array
    {
        return array_keys($this->importers);
    }

    /** @return list<string> */
    public function exportable(): array
    {
        return array_keys($this->exporters);
    }

    /**
     * A new instance each time: an importer keeps what it loaded for a chunk.
     *
     * @throws DatasetException If nothing is registered under the key.
     */
    public function importer(string $key): ImporterInterface
    {
        return app()->make($this->importers[$key] ?? throw DatasetException::notImportable($key));
    }

    /** @throws DatasetException If nothing is registered under the key. */
    public function exporter(string $key): ExporterInterface
    {
        return app()->make($this->exporters[$key] ?? throw DatasetException::notExportable($key));
    }
}
