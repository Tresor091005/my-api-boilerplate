<?php

declare(strict_types=1);

namespace Lahatre\Shared\Policies;

use Illuminate\Database\Eloquent\Model;
use Lahatre\Sentinel\Exceptions\UnknownPermission;
use Lahatre\Shared\Registries\MorphMapRegistry;
use LogicException;

abstract class BasePolicy
{
    protected function can(string $permission): bool
    {
        try {
            return authContext()->role()?->hasPermission($permission) ?? false;
        } catch (UnknownPermission) {
            return false;
        }
    }

    /** @param class-string<Model>|Model $model */
    protected function permissionName(string $action, string|Model $model): ?string
    {
        $alias = app(MorphMapRegistry::class)->getAlias($model);

        return $alias === null ? null : "{$alias}.{$action}";
    }

    /** @param class-string<Model>|Model $model */
    protected function canModel(string $action, string|Model $model): bool
    {
        $this->ensureDeclared($action, $model);

        $permission = $this->permissionName($action, $model);

        if ($permission === null) {
            return false;
        }

        return $this->can($permission) || ($action === 'view' && $this->canViewThroughAction($model));
    }

    /**
     * Any declared action not listed in withoutView grants view of the model.
     *
     * @param  class-string<Model>|Model  $model
     */
    private function canViewThroughAction(string|Model $model): bool
    {
        foreach (Permissions::actionsGrantingViewOf($model) as $action) {
            if ($this->can((string) $this->permissionName($action, $model))) {
                return true;
            }
        }

        return false;
    }

    protected function canOnModel(string $action, Model $model): bool
    {
        $this->ensureDeclared($action, $model);

        return isset($model->organization_id)
            && $model->organization_id === currentOrganizationId()
            && $this->canModel($action, $model);
    }

    /**
     * Tests fail on a permission the model's policy does not declare; production only denies it.
     *
     * @param  class-string<Model>|Model  $model
     */
    private function ensureDeclared(string $action, string|Model $model): void
    {
        if (!app()->environment('testing') || in_array($action, Permissions::actionsOf($model), true)) {
            return;
        }

        $class = is_string($model) ? $model : $model::class;

        throw new LogicException("The policy of {$class} does not declare the permission action [{$action}] in #[Permissions].");
    }
}
