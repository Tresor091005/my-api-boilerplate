<?php

declare(strict_types=1);

namespace Lahatre\Inventory\Policies;

use Illuminate\Contracts\Auth\Access\Authorizable;
use Lahatre\Inventory\Models\InventoryStock;
use Lahatre\Shared\Policies\BasePolicy;
use Lahatre\Shared\Policies\Permissions;

#[Permissions(['view', 'update'])]
class InventoryStockPolicy extends BasePolicy
{
    public function list(Authorizable $user): bool
    {
        return $this->canModel('view', InventoryStock::class);
    }

    public function update(Authorizable $user, InventoryStock $stock): bool
    {
        return $this->canOnModel('update', $stock);
    }
}
