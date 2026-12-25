<?php

declare(strict_types=1);

namespace Lahatre\Sale\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Lahatre\Sale\Enums\SaleReturnStatus;
use Lahatre\Sale\Models\Sale;
use Lahatre\Sale\Models\SaleReturn;
use Lahatre\Shared\Database\Factories\Concerns\ResolvesOrganizationId;

/**
 * @extends Factory<SaleReturn>
 */
class SaleReturnFactory extends Factory
{
    use ResolvesOrganizationId;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'organization_id' => $this->resolveOrganizationId(),
            'sale_id'         => fn (array $attributes): string => Sale::factory()->create(['organization_id' => $attributes['organization_id']])->id,
            'number'          => 'RT-'.fake()->unique()->numerify('########'),
            'status'          => SaleReturnStatus::Draft,
            'reason'          => 'Damaged box',
        ];
    }
}
