<?php

declare(strict_types=1);

namespace Lahatre\Sale\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Lahatre\Sale\Models\SaleLine;
use Lahatre\Sale\Models\SaleReturn;
use Lahatre\Sale\Models\SaleReturnLine;
use Lahatre\Shared\Database\Factories\Concerns\ResolvesOrganizationId;

/**
 * @extends Factory<SaleReturnLine>
 */
class SaleReturnLineFactory extends Factory
{
    use ResolvesOrganizationId;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'organization_id'   => $this->resolveOrganizationId(),
            'return_id'         => fn (array $attributes): string => SaleReturn::factory()->create(['organization_id' => $attributes['organization_id']])->id,
            'sale_line_id'      => fn (array $attributes): string => SaleLine::factory()->create(['organization_id' => $attributes['organization_id']])->id,
            'stock_location_id' => null,
            'fulfillment_id'    => null,
            'stock_id'          => null,
            'quantity'          => 1,
            'total_cost'        => null,
        ];
    }
}
