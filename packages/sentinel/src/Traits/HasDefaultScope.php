<?php

declare(strict_types=1);

namespace Lahatre\Sentinel\Traits;

use Illuminate\Database\Eloquent\Model;
use Lahatre\Sentinel\Settings;

/**
 * A new role or permission starts in the configured default scope. Set on construction rather than on
 * saving, so that it holds when model events are off, as in seeders using WithoutModelEvents.
 *
 * @mixin Model
 */
trait HasDefaultScope
{
    public function initializeHasDefaultScope(): void
    {
        if (!array_key_exists('scope', $this->attributes)) {
            $this->attributes['scope'] = Settings::defaultScope();
        }
    }
}
