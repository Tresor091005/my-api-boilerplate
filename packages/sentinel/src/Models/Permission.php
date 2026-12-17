<?php

declare(strict_types=1);

namespace Lahatre\Sentinel\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Lahatre\Sentinel\Exceptions\SentinelException;
use Lahatre\Sentinel\PermissionMemo;
use Lahatre\Sentinel\Settings;
use Lahatre\Sentinel\Traits\UsesConfiguredKey;

/**
 * @property int|string $id
 * @property string $name
 * @property string $scope
 */
class Permission extends Model
{
    use UsesConfiguredKey;

    protected $guarded = [];

    public function getTable(): string
    {
        return Settings::table('permissions');
    }

    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(
            Settings::roleModel(),
            Settings::table('role_has_permissions'),
            'permission_id',
            'role_id',
        );
    }

    /** Lowercase segments of letters, digits and underscores, joined by dots: `tax_tax.create`. */
    public const string NAME_FORMAT = '/^[a-z0-9_]+(\\.[a-z0-9_]+)*$/';

    protected static function booted(): void
    {
        static::saving(function (Permission $permission): void {
            if ($permission->isDirty('name')) {
                $permission->checkNameFormat();
            }

            if (!$permission->exists && $permission->getAttribute('scope') === null) {
                $permission->setAttribute('scope', Settings::defaultScope());
            }
        });

        $flush = function (): void {
            app(PermissionMemo::class)->flush();
        };

        static::saved($flush);
        static::deleted($flush);
    }

    private function checkNameFormat(): void
    {
        $name = $this->getAttribute('name');

        if (!is_string($name) || preg_match(self::NAME_FORMAT, $name) !== 1) {
            throw SentinelException::invalidPermissionName(is_scalar($name) ? (string) $name : get_debug_type($name));
        }
    }
}
