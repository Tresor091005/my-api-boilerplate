<?php

declare(strict_types=1);

namespace Lahatre\Catalog\Policies;

use Illuminate\Contracts\Auth\Access\Authorizable;
use Lahatre\Catalog\Models\Product;
use Lahatre\Shared\Policies\BasePolicy;
use Lahatre\Shared\Policies\Permissions;

#[Permissions(['view', 'create', 'update', 'delete', 'manage_prices', 'create_variant', 'update_variant', 'delete_variant'])]
class ProductPolicy extends BasePolicy
{
    /**
     * Determine whether the user can view any models.
     */
    public function list(Authorizable $user): bool
    {
        return $this->canModel('view', Product::class);
    }

    /**
     * Determine whether the user can view the model.
     */
    public function retrieve(Authorizable $user, Product $model): bool
    {
        return $this->canOnModel('view', $model);
    }

    /**
     * Determine whether the user can create models.
     */
    public function create(Authorizable $user): bool
    {
        return $this->canModel('create', Product::class);
    }

    /**
     * Determine whether the user can update the model.
     */
    public function update(Authorizable $user, Product $model): bool
    {
        return $this->canOnModel('update', $model);
    }

    /**
     * Add, change or remove the sale prices of the product's variants.
     */
    public function managePrices(Authorizable $user, Product $model): bool
    {
        return $this->canOnModel('manage_prices', $model);
    }

    public function createVariant(Authorizable $user, Product $model): bool
    {
        return $this->canOnModel('create_variant', $model);
    }

    public function updateVariant(Authorizable $user, Product $model): bool
    {
        return $this->canOnModel('update_variant', $model);
    }

    public function deleteVariant(Authorizable $user, Product $model): bool
    {
        return $this->canOnModel('delete_variant', $model);
    }

    /**
     * Determine whether the user can delete the model.
     */
    public function delete(Authorizable $user, Product $model): bool
    {
        return $this->canOnModel('delete', $model);
    }

    /**
     * Determine whether the user can restore the model.
     */
    public function restore(Authorizable $user, Product $model): bool
    {
        return false;
    }

    /**
     * Determine whether the user can permanently delete the model.
     */
    public function forceDelete(Authorizable $user, Product $model): bool
    {
        return false;
    }
}
