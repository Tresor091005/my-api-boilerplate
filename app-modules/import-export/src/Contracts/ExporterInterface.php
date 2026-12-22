<?php

declare(strict_types=1);

namespace Lahatre\ImportExport\Contracts;

use Carbon\CarbonInterface;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Lahatre\ImportExport\Data\ExportDefinition;

interface ExporterInterface
{
    public function definition(): ExportDefinition;

    /** @return array<string, list<ValidationRule|string|object>> */
    public function filterRules(): array;

    /**
     * The records to export, limited to the current organization, with the relations `row()` reads.
     *
     * @param  array<string, mixed>  $filters
     * @return Builder<covariant Model>
     */
    public function query(array $filters): Builder;

    /** @return array<string, string|bool|CarbonInterface|null> Values by column name. */
    public function row(Model $record): array;
}
