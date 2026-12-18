<?php

declare(strict_types=1);

namespace Lahatre\Inventory\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Lahatre\Inventory\Models\InventoryStock;
use Lahatre\Inventory\Models\InventoryStockBlock;
use Lahatre\Shared\Database\Factories\Concerns\ResolvesOrganizationId;

/**
 * @extends Factory<InventoryStockBlock>
 */
class InventoryStockBlockFactory extends Factory
{
    use ResolvesOrganizationId;

    public function definition(): array
    {
        $organizationId = $this->resolveOrganizationId();

        return [
            'organization_id' => $organizationId,
            'stock_id'        => InventoryStock::factory(['organization_id' => $organizationId]),
            'reference_type'  => 'sale_sale',
            'reference_id'    => Str::uuid7()->toString(),
            'quantity'        => 1,
        ];
    }
}
