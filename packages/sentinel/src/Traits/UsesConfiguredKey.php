<?php

declare(strict_types=1);

namespace Lahatre\Sentinel\Traits;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Lahatre\Sentinel\Settings;

/**
 * Key type of the package models, from sentinel.key_type. uuid and ulid keys are generated on create.
 *
 * @mixin Model
 */
trait UsesConfiguredKey
{
    public static function bootUsesConfiguredKey(): void
    {
        static::creating(function (Model $model): void {
            if ($model->getKey() !== null) {
                return;
            }

            match (Settings::keyType()) {
                'int'  => null,
                'uuid' => $model->setAttribute($model->getKeyName(), (string) Str::uuid7()),
                'ulid' => $model->setAttribute($model->getKeyName(), Str::lower((string) Str::ulid())),
            };
        });
    }

    public function getKeyType(): string
    {
        return Settings::keyType() === 'int' ? 'int' : 'string';
    }

    public function getIncrementing(): bool
    {
        return Settings::keyType() === 'int';
    }
}
