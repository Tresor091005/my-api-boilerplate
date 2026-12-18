<?php

declare(strict_types=1);

namespace Lahatre\Sentinel\Traits;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Lahatre\Sentinel\Settings;

/**
 * Key type of the package models, from sentinel.key_type. uuid and ulid keys are generated on insert the
 * way HasUuids does it, so also when model events are off. The methods stay untyped like Model's, so that
 * a subclass may use HasUuids or HasUlids.
 *
 * @mixin Model
 */
trait UsesConfiguredKey
{
    public function initializeUsesConfiguredKey(): void
    {
        $this->usesUniqueIds = Settings::keyType() !== 'int';
    }

    /** @return list<string> */
    public function uniqueIds()
    {
        return [$this->getKeyName()];
    }

    /** @return string|null */
    public function newUniqueId()
    {
        return match (Settings::keyType()) {
            'int'  => null,
            'uuid' => (string) Str::uuid7(),
            'ulid' => Str::lower((string) Str::ulid()),
        };
    }

    /** @return string */
    public function getKeyType()
    {
        return Settings::keyType() === 'int' ? 'int' : 'string';
    }

    /** @return bool */
    public function getIncrementing()
    {
        return Settings::keyType() === 'int';
    }
}
