<?php

declare(strict_types=1);

namespace Lahatre\Catalog\Policies;

use Illuminate\Contracts\Auth\Access\Authorizable;
use Lahatre\Catalog\Models\Bundle;
use Lahatre\Shared\Policies\BasePolicy;
use Lahatre\Shared\Policies\Permissions;

#[Permissions(['view', 'create', 'update', 'delete', 'manage_prices', 'assemble', 'manage_composition'])]
final class BundlePolicy extends BasePolicy
{
    /**
     * Determine whether the user can view any models.
     */
    public function list(Authorizable $user): bool
    {
        return $this->canModel('view', Bundle::class);
    }

    /**
     * Determine whether the user can view the model.
     */
    public function retrieve(Authorizable $user, Bundle $model): bool
    {
        return $this->canOnModel('view', $model);
    }

    /**
     * Determine whether the user can create models.
     */
    public function create(Authorizable $user): bool
    {
        return $this->canModel('create', Bundle::class);
    }

    /**
     * Determine whether the user can update the model.
     */
    public function update(Authorizable $user, Bundle $model): bool
    {
        return $this->canOnModel('update', $model);
    }

    /**
     * Add, change or remove the sale prices of the bundle.
     */
    public function managePrices(Authorizable $user, Bundle $model): bool
    {
        return $this->canOnModel('manage_prices', $model);
    }

    public function assemble(Authorizable $user, Bundle $model): bool
    {
        return $this->canOnModel('assemble', $model);
    }

    public function manageComposition(Authorizable $user, Bundle $model): bool
    {
        return $this->canOnModel('manage_composition', $model);
    }

    /**
     * Determine whether the user can delete the model.
     */
    public function delete(Authorizable $user, Bundle $model): bool
    {
        return $this->canOnModel('delete', $model);
    }

    /**
     * Determine whether the user can restore the model.
     */
    public function restore(Authorizable $user, Bundle $model): bool
    {
        return false;
    }

    /**
     * Determine whether the user can permanently delete the model.
     */
    public function forceDelete(Authorizable $user, Bundle $model): bool
    {
        return false;
    }
}
