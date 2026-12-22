<?php

declare(strict_types=1);

namespace Lahatre\ImportExport\Services;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Database\Eloquent\Model;
use Lahatre\ImportExport\Enums\ImportMode;
use Lahatre\ImportExport\Models\Export;
use Lahatre\ImportExport\Models\Import;
use Lahatre\ImportExport\Registries\DatasetRegistry;

/** What the current member may do with the records of a dataset, as the policy of its model decides. */
final readonly class DatasetAccess
{
    public function __construct(
        private Gate $gate,
        private DatasetRegistry $datasets,
    ) {}

    public function mayAskForImports(): bool
    {
        return $this->allows('create', Import::class);
    }

    public function mayAskForExports(): bool
    {
        return $this->allows('create', Export::class);
    }

    /** @return list<string> */
    public function visibleImports(): array
    {
        return array_values(array_filter(
            $this->datasets->importable(),
            fn (string $dataset): bool => $this->canView($this->datasets->importer($dataset)->definition()->model),
        ));
    }

    /** @return list<string> */
    public function visibleExports(): array
    {
        return array_values(array_filter(
            $this->datasets->exportable(),
            fn (string $dataset): bool => $this->canView($this->datasets->exporter($dataset)->definition()->model),
        ));
    }

    /** @return list<ImportMode> Modes the member may import the dataset with. */
    public function importModes(string $dataset): array
    {
        $model = $this->datasets->importer($dataset)->definition()->model;

        return array_values(array_filter(ImportMode::cases(), fn (ImportMode $mode): bool => $this->canImport($model, $mode)));
    }

    /** @throws AuthorizationException */
    public function authorizeReadingImport(string $dataset): void
    {
        $this->authorize($this->canView($this->datasets->importer($dataset)->definition()->model));
    }

    /**
     * @param  ImportMode|null  $mode  Null when not chosen yet: any allowed mode is enough.
     *
     * @throws AuthorizationException
     */
    public function authorizeImport(string $dataset, ?ImportMode $mode = null): void
    {
        $this->authorize($mode === null
            ? $this->importModes($dataset) !== []
            : in_array($mode, $this->importModes($dataset), true));
    }

    /** @throws AuthorizationException */
    public function authorizeExport(string $dataset): void
    {
        $this->authorize($this->canView($this->datasets->exporter($dataset)->definition()->model));
    }

    /** @param class-string<Model> $model */
    private function canView(string $model): bool
    {
        return $this->allows('list', $model);
    }

    /**
     * The `update` ability takes a record: any one of the organization stands for all of them.
     *
     * @param  class-string<Model>  $model
     */
    private function canImport(string $model, ImportMode $mode): bool
    {
        return (!$mode->creates() || $this->allows('create', $model))
            && (!$mode->updates() || $this->allows('update', new $model()->forceFill(['organization_id' => currentOrganizationId()])));
    }

    /** @param class-string<Model>|Model $target */
    private function allows(string $ability, string|Model $target): bool
    {
        return $this->gate->forUser(authContext()->user())->allows($ability, $target);
    }

    /** @throws AuthorizationException */
    private function authorize(bool $allowed): void
    {
        if (!$allowed) {
            throw new AuthorizationException;
        }
    }
}
