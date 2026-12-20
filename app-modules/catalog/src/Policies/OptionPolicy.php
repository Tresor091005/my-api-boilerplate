<?php

declare(strict_types=1);

namespace Lahatre\Catalog\Policies;

use Illuminate\Contracts\Auth\Access\Authorizable;
use Lahatre\Catalog\Models\Option;
use Lahatre\Shared\Policies\BasePolicy;
use Lahatre\Shared\Policies\Permissions;

#[Permissions(['view', 'create', 'update', 'delete'])]
class OptionPolicy extends BasePolicy
{
    public function list(Authorizable $user): bool
    {
        return $this->canModel('view', Option::class);
    }

    public function retrieve(Authorizable $user, Option $model): bool
    {
        return $this->canOnModel('view', $model);
    }

    public function create(Authorizable $user): bool
    {
        return $this->canModel('create', Option::class);
    }

    public function update(Authorizable $user, Option $model): bool
    {
        return $this->canOnModel('update', $model);
    }

    public function delete(Authorizable $user, Option $model): bool
    {
        return $this->canOnModel('delete', $model);
    }

    public function restore(Authorizable $user, Option $model): bool
    {
        return false;
    }

    public function forceDelete(Authorizable $user, Option $model): bool
    {
        return false;
    }
}
