<?php

declare(strict_types=1);

namespace Lahatre\Organization\Policies;

use Illuminate\Contracts\Auth\Access\Authorizable;
use Lahatre\Organization\Models\OrganizationSetting;
use Lahatre\Shared\Policies\BasePolicy;
use Lahatre\Shared\Policies\Permissions;

#[Permissions(['view', 'update'])]
class OrganizationSettingPolicy extends BasePolicy
{
    /** Any member reads the settings of the organization they work in, without a permission. */
    public function retrieveCurrent(Authorizable $user, OrganizationSetting $model): bool
    {
        return $model->organization_id === currentOrganizationId();
    }

    public function retrieve(Authorizable $user, OrganizationSetting $model): bool
    {
        return $this->canOnModel('view', $model);
    }

    public function update(Authorizable $user, OrganizationSetting $model): bool
    {
        return $this->canOnModel('update', $model);
    }
}
