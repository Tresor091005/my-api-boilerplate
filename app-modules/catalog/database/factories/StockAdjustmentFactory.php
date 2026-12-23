<?php

declare(strict_types=1);

namespace Lahatre\Catalog\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Lahatre\Catalog\Enums\StockAdjustmentMode;
use Lahatre\Catalog\Models\StockAdjustment;

/**
 * @extends Factory<StockAdjustment>
 */
class StockAdjustmentFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'id'                       => (string) Str::uuid7(),
            'organization_id'          => currentOrganizationId(),
            'mode'                     => StockAdjustmentMode::Absolute,
            'reason'                   => fake()->sentence(),
            'inventory_transaction_id' => null,
            'created_by'               => null,
        ];
    }
}
