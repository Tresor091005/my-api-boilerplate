<?php

declare(strict_types=1);

namespace Lahatre\Inventory\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Lahatre\Inventory\Models\InventoryItem;
use Lahatre\Inventory\Models\InventoryLocation;
use Lahatre\Inventory\Models\InventoryStock;
use Lahatre\Inventory\Services\CostBreakdown;
use Lahatre\Master\Models\Currency;
use Lahatre\Shared\Database\Factories\Concerns\ResolvesOrganizationId;
use Lahatre\Shared\Support\ProportionalSplit;

/**
 * @extends Factory<InventoryStock>
 */
class InventoryStockFactory extends Factory
{
    use ResolvesOrganizationId;

    public function definition(): array
    {
        $quantity = fake()->numberBetween(10, 1000);
        $organizationId = $this->resolveOrganizationId();

        return [
            'organization_id' => $organizationId,
            'item_id'         => InventoryItem::factory(['organization_id' => $organizationId]),
            'location_id'     => InventoryLocation::factory(['organization_id' => $organizationId]),
            'unit_cost'       => fake()->numberBetween(100, 5000),
            'currency_code'   => Currency::factory()->create()->code,
            'quantity'        => $quantity,
            'remaining'       => $quantity,
            'total_cost'      => fn (array $attributes): int => is_array($attributes['cost_breakdown'])
                ? CostBreakdown::cost($attributes['cost_breakdown'])
                : $attributes['unit_cost'] * $attributes['quantity'],
            'cost_breakdown' => fn (array $attributes): array => CostBreakdown::base($attributes['total_cost']),
            'on_hand_cost'   => fn (array $attributes): int => $attributes['total_cost'] - $this->costTaken($attributes),
            'base_unit_code' => fn (array $attributes): string => (string) InventoryItem::query()
                ->findOrFail($attributes['item_id'])
                ->base_unit_code,
            'expiration_date'   => null,
            'metadata'          => null,
            'exchange_metadata' => null,
        ];
    }

    /** @param array<string, mixed> $attributes */
    private function costTaken(array $attributes): int
    {
        $taken = $attributes['quantity'] - $attributes['remaining'] - ($attributes['blocked'] ?? 0);

        return $taken === 0
            ? 0
            : CostBreakdown::cost(ProportionalSplit::pieces($attributes['cost_breakdown'], held: $attributes['quantity'], taken: 0, taking: $taken));
    }
}
