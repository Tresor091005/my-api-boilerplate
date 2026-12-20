<?php

declare(strict_types=1);

namespace Lahatre\Iam\Diagnostics;

use Illuminate\Support\Facades\Schema;
use Lahatre\Iam\Enums\SysRole;
use Lahatre\Iam\Models\Permission;
use Lahatre\Iam\Models\Role;
use Lahatre\Iam\Services\PermissionCatalog;
use Laravel\Doctor\Diagnostic;
use Laravel\Doctor\Results\DiagnosticResult;
use Laravel\Doctor\Results\Message;

class PermissionCatalogIsSynced extends Diagnostic
{
    private const int LISTED = 5;

    public string $name = 'Permission catalog is in sync with the code';

    public string $group = 'application';

    /**
     * Get the diagnostic's named message definitions.
     *
     * @return array<string, string|Message>
     */
    protected function messages(): array
    {
        return [
            'not-migrated'       => 'The IAM tables do not exist yet.',
            'permissions-absent' => Message::make(
                summary: '{count} permission(s) declared by the code are missing from iam_permissions: {names}',
                remediation: 'Run `php artisan morph-map:cache` then `php artisan permissions:discover`.',
            ),
            'permissions-undeclared' => Message::make(
                summary: '{count} permission(s) in iam_permissions are no longer declared by any policy: {names}',
                remediation: 'Run `php artisan morph-map:cache` then `php artisan permissions:discover`.',
            ),
            'administrator-absent' => Message::make(
                summary: 'The global Administrator role does not exist.',
                remediation: 'Run `php artisan morph-map:cache` then `php artisan permissions:discover`.',
            ),
            'administrator-incomplete' => Message::make(
                summary: 'The Administrator role lacks {count} permission(s): {names}',
                remediation: 'Run `php artisan morph-map:cache` then `php artisan permissions:discover`.',
            ),
            'synced' => 'The permissions match those the policies declare and the Administrator role holds all of them.',
        ];
    }

    /**
     * Run the diagnostic.
     */
    public function check(): DiagnosticResult
    {
        if (!Schema::hasTable('iam_permissions') || !Schema::hasTable('iam_roles')) {
            return $this->skip('not-migrated');
        }

        $expected = app(PermissionCatalog::class)->expectedNames();
        $existing = Permission::query()->pluck('name')->all();
        $missing = array_values(array_diff($expected, $existing));

        if ($missing !== []) {
            return $this->fail('permissions-absent', ['count' => count($missing), 'names' => $this->list($missing)]);
        }

        $undeclared = array_values(array_diff($existing, $expected));

        if ($undeclared !== []) {
            return $this->fail('permissions-undeclared', ['count' => count($undeclared), 'names' => $this->list($undeclared)]);
        }

        $administrator = Role::query()->whereNull('team_id')->where('name', SysRole::Administrator->value)->first();

        if ($administrator === null) {
            return $this->fail('administrator-absent');
        }

        $lacking = array_values(array_diff($expected, $administrator->permissions()->pluck('name')->all()));

        return $lacking === []
            ? $this->pass('synced')
            : $this->fail('administrator-incomplete', ['count' => count($lacking), 'names' => $this->list($lacking)]);
    }

    /**
     * @param  list<string>  $names
     */
    private function list(array $names): string
    {
        $shown = implode(', ', array_slice($names, 0, self::LISTED));
        $hidden = count($names) - self::LISTED;

        return $hidden > 0 ? "{$shown} and {$hidden} more" : $shown;
    }
}
