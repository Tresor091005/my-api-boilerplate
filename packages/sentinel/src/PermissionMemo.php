<?php

declare(strict_types=1);

namespace Lahatre\Sentinel;

use Closure;

/**
 * Query results kept for one request or one job. Bound with scoped(); every write through the package
 * clears it.
 */
final class PermissionMemo
{
    /** @var array<string, array<string, mixed>> */
    private array $entries = [];

    /**
     * @template TValue
     *
     * @param  Closure(): TValue  $load
     * @return TValue
     */
    public function remember(string $bucket, string $key, Closure $load): mixed
    {
        if (!array_key_exists($bucket, $this->entries) || !array_key_exists($key, $this->entries[$bucket])) {
            $this->entries[$bucket][$key] = $load();
        }

        return $this->entries[$bucket][$key];
    }

    public function flush(): void
    {
        $this->entries = [];
    }
}
