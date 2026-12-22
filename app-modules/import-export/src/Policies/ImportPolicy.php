<?php

declare(strict_types=1);

namespace Lahatre\ImportExport\Policies;

use Illuminate\Contracts\Auth\Access\Authorizable;
use Lahatre\ImportExport\Models\Import;
use Lahatre\Shared\Policies\BasePolicy;
use Lahatre\Shared\Policies\Permissions;

/** Half of the access: DatasetAccess checks what the member may do with the records themselves. */
#[Permissions(['view', 'create'])]
class ImportPolicy extends BasePolicy
{
    public function list(Authorizable $user): bool
    {
        return $this->canModel('view', Import::class);
    }

    public function retrieve(Authorizable $user, Import $model): bool
    {
        return $this->canOnModel('view', $model);
    }

    public function create(Authorizable $user): bool
    {
        return $this->canModel('create', Import::class);
    }

    /** Every gesture that takes an uploaded file to its import. */
    public function update(Authorizable $user, Import $model): bool
    {
        return $this->canOnModel('create', $model);
    }

    public function delete(Authorizable $user, Import $model): bool
    {
        return false;
    }

    public function restore(Authorizable $user, Import $model): bool
    {
        return false;
    }

    public function forceDelete(Authorizable $user, Import $model): bool
    {
        return false;
    }
}
