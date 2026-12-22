<?php

declare(strict_types=1);

namespace Lahatre\ImportExport\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Lahatre\ImportExport\Enums\FileFormat;
use Lahatre\ImportExport\Models\Export;
use Lahatre\Shared\Database\Factories\Concerns\ResolvesOrganizationId;

/**
 * @extends Factory<Export>
 */
class ExportFactory extends Factory
{
    use ResolvesOrganizationId;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'organization_id' => $this->resolveOrganizationId(),
            'dataset'         => 'customers',
            'format'          => FileFormat::Xlsx,
            'columns'         => ['reference', 'name'],
            'filters'         => [],
        ];
    }
}
