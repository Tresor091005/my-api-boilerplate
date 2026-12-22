<?php

declare(strict_types=1);

namespace Lahatre\ImportExport\Support;

/** The values of one field over a whole file, to find those that several rows share. */
final class RepeatedKeys
{
    /** @var array<string, int> Rows by key. */
    private array $rows = [];

    public function note(string $key): void
    {
        $this->rows[$key] = ($this->rows[$key] ?? 0) + 1;
    }

    public function holds(string $key): bool
    {
        return isset($this->rows[$key]);
    }

    public function isRepeated(string $key): bool
    {
        return ($this->rows[$key] ?? 0) > 1;
    }
}
