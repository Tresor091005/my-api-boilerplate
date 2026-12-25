<?php

declare(strict_types=1);

namespace Lahatre\ImportExport\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Lahatre\ImportExport\Models\ExpectedWrite;
use Lahatre\ImportExport\Models\Import;

/**
 * @extends Factory<ExpectedWrite>
 */
class ExpectedWriteFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'import_id'       => Import::factory(),
            'organization_id' => fn (array $attributes): string => Import::query()->findOrFail($attributes['import_id'])->organization_id,
            'row_number'      => fake()->unique()->numberBetween(2, 100_000),
            'changes'         => [hash('xxh3', fake()->word())],
        ];
    }
}
