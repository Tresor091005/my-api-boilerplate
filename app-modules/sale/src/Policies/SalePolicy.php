<?php

declare(strict_types=1);

namespace Lahatre\Sale\Policies;

use Illuminate\Contracts\Auth\Access\Authorizable;
use Lahatre\Sale\Models\Sale;
use Lahatre\Shared\Policies\BasePolicy;
use Lahatre\Shared\Policies\Permissions;

/** A sale is never deleted, so there is no delete ability. */
#[Permissions(['view', 'create', 'update', 'approve', 'confirm', 'cancel', 'keep_approved_prices', 'change_sources', 'create_fulfillment', 'update_fulfillment', 'delete_fulfillment', 'prepare_fulfillment', 'complete_fulfillment', 'cancel_fulfillment', 'create_return', 'update_return', 'delete_return', 'complete_return', 'cancel_return'], withoutView: ['keep_approved_prices'])]
class SalePolicy extends BasePolicy
{
    public function list(Authorizable $user): bool
    {
        return $this->canModel('view', Sale::class);
    }

    public function retrieve(Authorizable $user, Sale $model): bool
    {
        return $this->canOnModel('view', $model);
    }

    public function create(Authorizable $user): bool
    {
        return $this->canModel('create', Sale::class);
    }

    /** Writing a draft, and the gestures that move it back and forth. */
    public function update(Authorizable $user, Sale $model): bool
    {
        return $this->canOnModel('update', $model);
    }

    public function approve(Authorizable $user, Sale $model): bool
    {
        return $this->canOnModel('approve', $model);
    }

    public function confirm(Authorizable $user, Sale $model): bool
    {
        return $this->canOnModel('confirm', $model);
    }

    public function cancel(Authorizable $user, Sale $model): bool
    {
        return $this->canOnModel('cancel', $model);
    }

    /** Selling at the approved prices when the catalog moved since: granting a price. */
    public function keepApprovedPrices(Authorizable $user, Sale $model): bool
    {
        return $this->canOnModel('keep_approved_prices', $model);
    }

    /** Replacing where the goods of a validated sale leave from, keeping its approval. */
    public function changeSources(Authorizable $user, Sale $model): bool
    {
        return $this->canOnModel('change_sources', $model);
    }

    public function createFulfillment(Authorizable $user, Sale $model): bool
    {
        return $this->canOnModel('create_fulfillment', $model);
    }

    public function updateFulfillment(Authorizable $user, Sale $model): bool
    {
        return $this->canOnModel('update_fulfillment', $model);
    }

    public function deleteFulfillment(Authorizable $user, Sale $model): bool
    {
        return $this->canOnModel('delete_fulfillment', $model);
    }

    /** Making a fulfillment ready, and taking it back to draft. */
    public function prepareFulfillment(Authorizable $user, Sale $model): bool
    {
        return $this->canOnModel('prepare_fulfillment', $model);
    }

    public function completeFulfillment(Authorizable $user, Sale $model): bool
    {
        return $this->canOnModel('complete_fulfillment', $model);
    }

    /** Erasing a completed fulfillment recorded by mistake. */
    public function cancelFulfillment(Authorizable $user, Sale $model): bool
    {
        return $this->canOnModel('cancel_fulfillment', $model);
    }

    public function createReturn(Authorizable $user, Sale $model): bool
    {
        return $this->canOnModel('create_return', $model);
    }

    public function updateReturn(Authorizable $user, Sale $model): bool
    {
        return $this->canOnModel('update_return', $model);
    }

    public function deleteReturn(Authorizable $user, Sale $model): bool
    {
        return $this->canOnModel('delete_return', $model);
    }

    public function completeReturn(Authorizable $user, Sale $model): bool
    {
        return $this->canOnModel('complete_return', $model);
    }

    /** Erasing a completed return recorded by mistake. */
    public function cancelReturn(Authorizable $user, Sale $model): bool
    {
        return $this->canOnModel('cancel_return', $model);
    }

    public function delete(Authorizable $user, Sale $model): bool
    {
        return false;
    }

    public function restore(Authorizable $user, Sale $model): bool
    {
        return false;
    }

    public function forceDelete(Authorizable $user, Sale $model): bool
    {
        return false;
    }
}
