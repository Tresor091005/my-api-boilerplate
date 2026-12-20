<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Lahatre\Iam\Diagnostics\GeoipDatabaseIsAvailable;
use Lahatre\Iam\Diagnostics\GoogleSignInIsConfigured;
use Lahatre\Iam\Diagnostics\PermissionCatalogIsSynced;
use Lahatre\Iam\Enums\SysRole;
use Lahatre\Iam\Models\Permission;
use Lahatre\Iam\Models\Role;
use Laravel\Doctor\Facades\Doctor;
use Laravel\Doctor\Results\Status;

uses(RefreshDatabase::class);

it('registers the IAM diagnostics', function (): void {
    expect(Doctor::registered())
        ->toContain(GeoipDatabaseIsAvailable::class)
        ->toContain(GoogleSignInIsConfigured::class)
        ->toContain(PermissionCatalogIsSynced::class);
});

it('reports a missing GeoIP database', function (): void {
    config(['services.geoip.database' => storage_path('app/private/missing-GeoLite2-City.mmdb')]);

    $result = app(GeoipDatabaseIsAvailable::class)->check();

    expect($result->status)->toBe(Status::Fail)
        ->and($result->code)->toBe('geoip-database-is-available.missing');
});

it('fails when a permission the code declares is missing from the catalog', function (): void {
    Artisan::call('permissions:discover');
    Permission::query()->where('name', 'catalog_product.view')->delete();

    $result = app(PermissionCatalogIsSynced::class)->check();

    expect($result->status)->toBe(Status::Fail)
        ->and($result->code)->toBe('permission-catalog-is-synced.permissions-absent')
        ->and($result->summary)->toContain('catalog_product.view');
});

it('fails when the catalog holds a permission no policy declares', function (): void {
    Artisan::call('permissions:discover');
    Permission::query()->create(['name' => 'sale_sale.delete']);

    $result = app(PermissionCatalogIsSynced::class)->check();

    expect($result->status)->toBe(Status::Fail)
        ->and($result->code)->toBe('permission-catalog-is-synced.permissions-undeclared')
        ->and($result->summary)->toContain('sale_sale.delete');
});

it('fails when the Administrator role lacks a permission', function (): void {
    Artisan::call('permissions:discover');
    $administrator = Role::query()->whereNull('team_id')->where('name', SysRole::Administrator->value)->firstOrFail();
    $administrator->permissions()->detach(Permission::query()->where('name', 'catalog_product.view')->value('id'));

    $result = app(PermissionCatalogIsSynced::class)->check();

    expect($result->status)->toBe(Status::Fail)
        ->and($result->code)->toBe('permission-catalog-is-synced.administrator-incomplete')
        ->and($result->summary)->toContain('catalog_product.view');
});

it('passes when the catalog matches the declared permissions and the Administrator holds them', function (): void {
    Artisan::call('permissions:discover');

    expect(app(PermissionCatalogIsSynced::class)->check()->status)->toBe(Status::Pass);
});

it('fails in production when the Google client id is missing', function (): void {
    app()['env'] = 'production';
    config(['services.google.client_id' => null]);

    $result = app(GoogleSignInIsConfigured::class)->check();

    expect($result->status)->toBe(Status::Fail)
        ->and($result->code)->toBe('google-sign-in-is-configured.missing');
});

it('skips locally when the Google client id is missing and passes when it is set', function (): void {
    config(['services.google.client_id' => '']);
    expect(app(GoogleSignInIsConfigured::class)->check()->status)->toBe(Status::Skip);

    config(['services.google.client_id' => 'client-id.apps.googleusercontent.com']);
    expect(app(GoogleSignInIsConfigured::class)->check()->status)->toBe(Status::Pass);
});
