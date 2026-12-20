<?php

declare(strict_types=1);

namespace Lahatre\Tax\Policies;

use Illuminate\Contracts\Auth\Access\Authorizable;
use Lahatre\Shared\Policies\BasePolicy;
use Lahatre\Shared\Policies\Permissions;
use Lahatre\Tax\Models\Tax;

#[Permissions(['view', 'create', 'update', 'delete'])]
class TaxPolicy extends BasePolicy
{
    /**
     * Determine whether the user can view any models.
     */
    public function list(Authorizable $user): bool
    {
        return $this->canModel('view', Tax::class);
    }

    /**
     * Determine whether the user can view the model.
     */
    public function retrieve(Authorizable $user, Tax $model): bool
    {
        return $this->canOnModel('view', $model);
    }

    /**
     * Determine whether the user can create models.
     */
    public function create(Authorizable $user): bool
    {
        return $this->canModel('create', Tax::class);
    }

    /**
     * Determine whether the user can update the model.
     */
    public function update(Authorizable $user, Tax $model): bool
    {
        return $this->canOnModel('update', $model);
    }

    /**
     * Determine whether the user can delete the model.
     */
    public function delete(Authorizable $user, Tax $model): bool
    {
        return $this->canOnModel('delete', $model);
    }

    /**
     * Determine whether the user can restore the model.
     */
    public function restore(Authorizable $user, Tax $model): bool
    {
        return false;
    }

    /**
     * Determine whether the user can permanently delete the model.
     */
    public function forceDelete(Authorizable $user, Tax $model): bool
    {
        return false;
    }
}
