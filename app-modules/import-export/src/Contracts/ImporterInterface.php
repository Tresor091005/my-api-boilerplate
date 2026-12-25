<?php

declare(strict_types=1);

namespace Lahatre\ImportExport\Contracts;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Eloquent\Model;
use Lahatre\ImportExport\Data\ImportContext;
use Lahatre\ImportExport\Data\ImportDefinition;
use Lahatre\ImportExport\Data\ImportRow;

/**
 * What a module implements so its records can be imported. One instance serves one job, chunk after chunk,
 * inside the organization and as the member who asked for the import.
 */
interface ImporterInterface
{
    public function definition(): ImportDefinition;

    /**
     * Loads in bulk what the rows of one chunk need: their records and their references.
     * It replaces what the previous chunk loaded; the other methods must not query per row to find them.
     * When the context writes, it locks these records, so nobody changes them between this reading and the writes.
     *
     * @param  list<ImportRow>  $rows
     */
    public function prepare(array $rows, ImportContext $context): void;

    /**
     * The records a row may be about, among what `prepare()` loaded. Several mean nobody can tell: the row is rejected.
     *
     * @return list<Model>
     */
    public function matches(ImportRow $row): array;

    /**
     * Rules by field of what the row writes; the fields a creation requires are already required.
     *
     * @return array<string, list<ValidationRule|callable|string|object>>
     */
    public function rules(ImportRow $row, ?Model $existing): array;

    /** Creates through the module's own service. */
    public function create(ImportRow $row): void;

    /**
     * The fields the row would write, with the value each one replaces: null when there is none.
     * Empty when the existing record already holds everything `ImportRow::toWrite()` gives.
     *
     * @return array<string, string|bool|null>
     */
    public function changes(?Model $existing, ImportRow $row): array;

    /** Updates through the module's own service; a field absent from the row keeps its value. */
    public function update(Model $existing, ImportRow $row): void;
}
