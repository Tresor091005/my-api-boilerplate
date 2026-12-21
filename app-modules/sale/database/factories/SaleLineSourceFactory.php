<?php

declare(strict_types=1);

namespace Lahatre\Sale\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Lahatre\Catalog\Models\StockLocation;
use Lahatre\Sale\Models\SaleLine;
use Lahatre\Sale\Models\SaleLineSource;
use Lahatre\Shared\Database\Factories\Concerns\ResolvesOrganizationId;

/**
 * @extends Factory<SaleLineSource>
 */
class SaleLineSourceFactory extends Factory
{
    use ResolvesOrganizationId;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'organization_id'    => $this->resolveOrganizationId(),
            'sale_line_id'       => fn (array $attributes): string => SaleLine::factory()->create(['organization_id' => $attributes['organization_id']])->id,
            'stock_location_id'  => fn (array $attributes): string => StockLocation::factory()->create(['organization_id' => $attributes['organization_id']])->id,
            'quantity'           => 1,
            'delivered_quantity' => 0,
            'stock_ids'          => null,
        ];
    }
}
