<?php

declare(strict_types=1);

namespace Lahatre\Sale\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Lahatre\Sale\Models\FulfillmentLine;
use Lahatre\Sale\Models\FulfillmentLineLoss;
use Lahatre\Shared\Database\Factories\Concerns\ResolvesOrganizationId;

/**
 * @extends Factory<FulfillmentLineLoss>
 */
class FulfillmentLineLossFactory extends Factory
{
    use ResolvesOrganizationId;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'organization_id'     => $this->resolveOrganizationId(),
            'fulfillment_line_id' => fn (array $attributes): string => FulfillmentLine::factory()->create(['organization_id' => $attributes['organization_id'], 'lost_quantity' => 1])->id,
            'out_movement_id'     => fn (): string => (string) Str::uuid7(),
            'quantity'            => 1,
            'total_cost'          => 0,
        ];
    }
}
