<?php

declare(strict_types=1);

namespace Lahatre\Sale\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Lahatre\Sale\Models\FulfillmentLine;
use Lahatre\Sale\Models\SaleReturnLine;
use Lahatre\Sale\Models\SaleReturnLineOrigin;
use Lahatre\Shared\Database\Factories\Concerns\ResolvesOrganizationId;

/**
 * @extends Factory<SaleReturnLineOrigin>
 */
class SaleReturnLineOriginFactory extends Factory
{
    use ResolvesOrganizationId;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'organization_id'     => $this->resolveOrganizationId(),
            'return_line_id'      => fn (array $attributes): string => SaleReturnLine::factory()->create(['organization_id' => $attributes['organization_id']])->id,
            'fulfillment_line_id' => fn (array $attributes): string => FulfillmentLine::factory()->create(['organization_id' => $attributes['organization_id']])->id,
            'out_movement_id'     => null,
            'quantity'            => 1,
            'total_cost'          => null,
            'cost_breakdown'      => null,
        ];
    }
}
