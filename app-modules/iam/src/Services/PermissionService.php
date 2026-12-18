<?php

declare(strict_types=1);

namespace Lahatre\Iam\Services;

use Illuminate\Database\Eloquent\Collection;
use Lahatre\Iam\Models\Permission;

class PermissionService
{
    /** @return Collection<int, Permission> */
    public function all(): Collection
    {
        return Permission::query()
            ->orderBy('name')
            ->get();
    }
}
