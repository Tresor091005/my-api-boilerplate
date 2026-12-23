<?php

declare(strict_types=1);

namespace Lahatre\Catalog\Policies;

use Illuminate\Contracts\Auth\Access\Authorizable;
use Lahatre\Catalog\Models\StockAdjustment;
use Lahatre\Shared\Policies\BasePolicy;
use Lahatre\Shared\Policies\Permissions;

#[Permissions(['view', 'create'])]
class StockAdjustmentPolicy extends BasePolicy
{
    public function list(Authorizable $user): bool
    {
        return $this->canModel('view', StockAdjustment::class);
    }

    public function retrieve(Authorizable $user, StockAdjustment $model): bool
    {
        return $this->canOnModel('view', $model);
    }

    public function create(Authorizable $user): bool
    {
        return $this->canModel('create', StockAdjustment::class);
    }
}
