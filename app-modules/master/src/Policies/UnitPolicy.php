<?php

declare(strict_types=1);

namespace Lahatre\Master\Policies;

use Illuminate\Contracts\Auth\Access\Authorizable;
use Lahatre\Master\Models\Unit;
use Lahatre\Shared\Policies\BasePolicy;
use Lahatre\Shared\Policies\Permissions;

#[Permissions(['view', 'create', 'update'])]
class UnitPolicy extends BasePolicy
{
    /**
     * Determine whether the user can view any models.
     */
    public function list(Authorizable $user): bool
    {
        return $this->canModel('view', Unit::class);
    }

    /**
     * Determine whether the user can write units: each kind of write needs its permission.
     */
    public function upsert(Authorizable $user, bool $creates, bool $updates): bool
    {
        return (!$creates || $this->canModel('create', Unit::class))
            && (!$updates || $this->canModel('update', Unit::class));
    }
}
