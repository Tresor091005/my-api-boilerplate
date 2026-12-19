<?php

declare(strict_types=1);

namespace Lahatre\Iam\Console\Commands;

use Illuminate\Console\Command;
use Lahatre\Iam\Enums\SysRole;
use Lahatre\Iam\Models\Permission;
use Lahatre\Iam\Models\Role;
use Lahatre\Iam\Services\PermissionCatalog;

class DiscoverSysPermissions extends Command
{
    protected $signature = 'permissions:discover';

    protected $description = 'Discover models from all modules and create CRUD permissions and default roles.';

    public function handle(PermissionCatalog $catalog): int
    {
        $this->info(__('iam::console.discovery.starting'));

        $this->info(__('iam::console.discovery.scanning', ['path' => 'configured model namespaces']));

        ['models' => $models, 'unregistered' => $unregisteredModels] = $catalog->scan();

        foreach ($models as $model) {
            if ($model['skipped']) {
                $this->line(__('iam::console.discovery.skipped_model', ['model' => $model['alias']]));

                continue;
            }

            $this->line(__('iam::console.discovery.discovered_model', ['class' => $model['class'], 'model' => $model['alias']]));

            foreach ($model['actions'] as $action) {
                $permissionName = "{$model['alias']}.{$action}";
                Permission::firstOrCreate(['name' => $permissionName]);
                $this->line(__('iam::console.discovery.created_permission', ['name' => $permissionName]));
            }
        }

        if ($unregisteredModels !== []) {
            $this->warn(__('iam::console.discovery.skipped_models_summary', [
                'count'   => count($unregisteredModels),
                'classes' => implode(', ', $unregisteredModels),
            ]));
        }

        $this->info(__('iam::console.discovery.completed_syncing'));

        // Create Administrator role and assign all permissions
        $adminRole = Role::updateOrCreate(
            [
                'team_id' => null,
                'name'    => SysRole::Administrator->value,
            ],
            ['description' => null]
        );
        $adminRole->syncPermissions(Permission::query()->get());
        $this->line(__('iam::console.discovery.synced_administrator'));

        $this->info(__('iam::console.discovery.success'));

        return self::SUCCESS;
    }
}
