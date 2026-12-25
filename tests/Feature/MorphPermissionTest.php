<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Lahatre\Catalog\Models\CatalogItem;
use Lahatre\Catalog\Models\Product;
use Lahatre\Iam\Enums\SysRole;
use Lahatre\Iam\Models\Permission;
use Lahatre\Iam\Models\Role;
use Lahatre\Iam\Services\PermissionCatalog;
use Lahatre\Master\Models\Note;
use Lahatre\Sale\Models\Sale;
use Lahatre\Shared\Policies\BasePolicy;
use Lahatre\Shared\Registries\MorphMapRegistry;

uses(RefreshDatabase::class);

it('uses morph aliases as model permission namespaces', function (): void {
    $registry = app(MorphMapRegistry::class);
    $policy = new class extends BasePolicy
    {
        public function resolve(string $action, string $model): ?string
        {
            return $this->permissionName($action, $model);
        }
    };

    expect($registry->getAlias(Product::class))->toBe('catalog_product')
        ->and($policy->resolve('view', Product::class))->toBe('catalog_product.view')
        ->and($registry->getAlias(CatalogItem::class))->toBe('catalog_item')
        ->and($policy->resolve('view', CatalogItem::class))->toBe('catalog_item.view')
        ->and($registry->getModel('catalog_product'))->toBe(Product::class);
});

it('discovers namespaced permissions without basename collisions', function (): void {
    Artisan::call('permissions:discover');

    expect(Permission::query()->where('name', 'catalog_product.view')->exists())->toBeTrue()
        ->and(Permission::query()->where('name', 'products.view')->exists())->toBeFalse()
        ->and(Permission::query()->where('name', 'master_note.pin')->exists())->toBeTrue()
        ->and(Permission::query()->where('name', 'master_note.mention')->exists())->toBeTrue()
        ->and(Permission::query()->where('name', 'master_note.visibility_organization')->exists())->toBeTrue()
        ->and(Permission::query()->where('name', 'catalog_bundle_item.create')->exists())->toBeFalse()
        ->and(Permission::query()->where('name', 'catalog_option_value.create')->exists())->toBeFalse()
        ->and(Permission::query()->where('name', 'catalog_product_variant.create')->exists())->toBeFalse()
        ->and(Permission::query()->where('name', 'master_address.create')->exists())->toBeFalse()
        ->and(Permission::query()->where('name', 'master_contact.create')->exists())->toBeFalse()
        ->and(app(MorphMapRegistry::class)->getAlias(Note::class))->toBe('master_note')
        ->and(Role::query()->whereNull('team_id')->pluck('name')->all())
        ->toBe([SysRole::Administrator->value]);
});

it('names read permissions view, never list or retrieve', function (): void {
    Artisan::call('permissions:discover');

    expect(Permission::query()->where('name', 'catalog_product.view')->exists())->toBeTrue()
        ->and(Permission::query()->where('name', 'like', '%.list')->exists())->toBeFalse()
        ->and(Permission::query()->where('name', 'like', '%.retrieve')->exists())->toBeFalse();
});

it('deletes a permission the code no longer declares together with its role grant', function (): void {
    Artisan::call('permissions:discover');
    $stale = Permission::query()->create(['name' => 'catalog_product.retrieve']);
    $role = Role::factory()->create(['team_id' => null]);
    $role->givePermission($stale);

    Artisan::call('permissions:discover');

    expect(Permission::query()->where('name', 'catalog_product.retrieve')->exists())->toBeFalse()
        ->and(DB::table('iam_role_has_permissions')->where('role_id', $role->id)->count())->toBe(0)
        ->and(Permission::query()->where('name', 'catalog_product.view')->exists())->toBeTrue();
});

it('creates exactly the permissions the policies declare', function (): void {
    Artisan::call('permissions:discover');

    $names = Permission::query()->pluck('name')->all();

    expect($names)->toEqualCanonicalizing(app(PermissionCatalog::class)->expectedNames())
        ->and(array_values(array_filter($names, fn (string $name): bool => str_starts_with($name, 'sale_sale.'))))
        ->toEqualCanonicalizing([
            'sale_sale.view', 'sale_sale.create', 'sale_sale.update',
            'sale_sale.approve', 'sale_sale.confirm', 'sale_sale.cancel', 'sale_sale.keep_approved_prices', 'sale_sale.change_sources',
            'sale_sale.create_fulfillment', 'sale_sale.update_fulfillment', 'sale_sale.delete_fulfillment',
            'sale_sale.prepare_fulfillment', 'sale_sale.complete_fulfillment', 'sale_sale.cancel_fulfillment',
            'sale_sale.create_return', 'sale_sale.update_return', 'sale_sale.delete_return', 'sale_sale.complete_return', 'sale_sale.cancel_return',
        ])
        ->and(Permission::query()->where('name', 'like', 'sale_line.%')->exists())->toBeFalse()
        ->and(Permission::query()->where('name', 'like', 'billing_checkout.%')->exists())->toBeFalse();
});

it('throws in tests when a policy checks a permission its model does not declare, and only denies elsewhere', function (): void {
    $policy = new class extends BasePolicy
    {
        public function check(string $action): bool
        {
            return $this->canModel($action, Sale::class);
        }
    };

    expect(fn (): bool => $policy->check('delete'))->toThrow(LogicException::class)
        ->and($policy->check('view'))->toBeFalse();

    app()['env'] = 'production';

    expect($policy->check('delete'))->toBeFalse();
});
