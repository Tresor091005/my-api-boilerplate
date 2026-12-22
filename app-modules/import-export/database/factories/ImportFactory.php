<?php

declare(strict_types=1);

namespace Lahatre\ImportExport\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Lahatre\ImportExport\Enums\FileFormat;
use Lahatre\ImportExport\Models\Import;
use Lahatre\Shared\Database\Factories\Concerns\ResolvesOrganizationId;

/**
 * @extends Factory<Import>
 */
class ImportFactory extends Factory
{
    use ResolvesOrganizationId;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'organization_id' => $this->resolveOrganizationId(),
            'dataset'         => 'customers',
            'original_name'   => 'customers.csv',
            'format'          => FileFormat::Csv,
            'size'            => 100,
            'layout'          => ['sheet' => null, 'header_row' => 1, 'delimiter' => 'semicolon'],
            'sheets'          => [],
            'columns'         => [['position' => 1, 'name' => 'reference'], ['position' => 2, 'name' => 'name']],
            'preview'         => [['row' => 2, 'cells' => ['C1', 'Acme']]],
        ];
    }
}
