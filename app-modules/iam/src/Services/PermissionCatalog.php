<?php

declare(strict_types=1);

namespace Lahatre\Iam\Services;

use Illuminate\Support\Facades\Gate;
use Lahatre\Shared\Policies\Permissions;
use Lahatre\Shared\Registries\MorphMapRegistry;
use Lahatre\Shared\Support\ModelFinder;

/**
 * The permissions the code declares: the #[Permissions] actions of each model's policy.
 */
class PermissionCatalog
{
    public function __construct(private readonly MorphMapRegistry $morphMapRegistry) {}

    /**
     * Scan every model, in discovery order, with its alias, policy and declared actions.
     * A model without policy or attribute declares no action.
     *
     * @return array{models: list<array{class: string, alias: string, policy: class-string|null, actions: list<string>}>, unregistered: list<string>}
     */
    public function scan(): array
    {
        $models = [];
        $unregistered = [];

        foreach (ModelFinder::getAllModels() as $class) {
            $alias = $this->morphMapRegistry->getAlias($class);

            if ($alias === null) {
                $unregistered[] = $class;

                continue;
            }

            $policy = Gate::getPolicyFor($class);

            $models[] = [
                'class'   => $class,
                'alias'   => $alias,
                'policy'  => $policy === null ? null : $policy::class,
                'actions' => $policy === null ? [] : array_values(array_unique(Permissions::of($policy)?->actions ?? [])),
            ];
        }

        return ['models' => $models, 'unregistered' => $unregistered];
    }

    /**
     * Every permission name the code declares.
     *
     * @return list<string>
     */
    public function expectedNames(): array
    {
        $names = [];

        foreach ($this->scan()['models'] as $model) {
            foreach ($model['actions'] as $action) {
                $names[] = "{$model['alias']}.{$action}";
            }
        }

        return $names;
    }
}
