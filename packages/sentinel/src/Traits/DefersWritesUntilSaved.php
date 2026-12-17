<?php

declare(strict_types=1);

namespace Lahatre\Sentinel\Traits;

use Closure;
use Illuminate\Database\Eloquent\Model;

/**
 * Writes on a model not saved yet wait for its first save, and belong to that instance only.
 *
 * @mixin Model
 */
trait DefersWritesUntilSaved
{
    /** @var list<Closure(): void> */
    private array $sentinelPendingWrites = [];

    public static function bootDefersWritesUntilSaved(): void
    {
        static::saved(function (self $model): void {
            $pending = $model->sentinelPendingWrites;
            $model->sentinelPendingWrites = [];

            foreach ($pending as $write) {
                $write();
            }
        });
    }

    /** @param Closure(): void $write */
    private function writeWhenSaved(Closure $write): void
    {
        if ($this->exists) {
            $write();

            return;
        }

        $this->sentinelPendingWrites[] = $write;
    }
}
