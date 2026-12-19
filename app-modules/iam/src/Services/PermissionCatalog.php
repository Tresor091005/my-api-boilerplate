<?php

declare(strict_types=1);

namespace Lahatre\Iam\Services;

use Lahatre\Shared\Registries\MorphMapRegistry;
use Lahatre\Shared\Support\ModelFinder;

/**
 * The permissions the code declares: CRUD and additional actions of every model with a morph alias.
 */
class PermissionCatalog
{
    private const array BASE_ACTIONS = ['list', 'retrieve', 'create', 'update', 'delete'];

    public function __construct(private readonly MorphMapRegistry $morphMapRegistry) {}

    /**
     * Scan every model, in discovery order, with the alias and actions it gets.
     *
     * @return array{models: list<array{class: string, alias: string, skipped: bool, actions: list<string>}>, unregistered: list<string>}
     */
    public function scan(): array
    {
        $additionalActions = config('iam.system_permissions.additional_actions', []);
        $skippedModels = config('iam.system_permissions.skip_models', []);
        $models = [];
        $unregistered = [];

        foreach (ModelFinder::getAllModels() as $class) {
            $alias = $this->morphMapRegistry->getAlias($class);

            if ($alias === null) {
                $unregistered[] = $class;

                continue;
            }

            $skipped = in_array($alias, $skippedModels, true);

            $models[] = [
                'class'   => $class,
                'alias'   => $alias,
                'skipped' => $skipped,
                'actions' => $skipped ? [] : array_values(array_unique([
                    ...self::BASE_ACTIONS,
                    ...($additionalActions[$alias] ?? []),
                ])),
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
