<?php

declare(strict_types=1);

namespace Lahatre\ImportExport\Policies;

use Illuminate\Contracts\Auth\Access\Authorizable;
use Lahatre\ImportExport\Models\Export;
use Lahatre\Shared\Policies\BasePolicy;
use Lahatre\Shared\Policies\Permissions;

/** Half of the access: DatasetAccess checks what the member may do with the records themselves. */
#[Permissions(['view', 'create'])]
class ExportPolicy extends BasePolicy
{
    public function list(Authorizable $user): bool
    {
        return $this->canModel('view', Export::class);
    }

    public function retrieve(Authorizable $user, Export $model): bool
    {
        return $this->canOnModel('view', $model);
    }

    public function create(Authorizable $user): bool
    {
        return $this->canModel('create', Export::class);
    }

    public function update(Authorizable $user, Export $model): bool
    {
        return false;
    }

    public function delete(Authorizable $user, Export $model): bool
    {
        return false;
    }

    public function restore(Authorizable $user, Export $model): bool
    {
        return false;
    }

    public function forceDelete(Authorizable $user, Export $model): bool
    {
        return false;
    }
}
