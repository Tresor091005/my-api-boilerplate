<?php

declare(strict_types=1);

namespace Lahatre\Sentinel;

use BackedEnum;
use Illuminate\Database\Eloquent\Model;
use Lahatre\Sentinel\Exceptions\SentinelException;

/**
 * Current team and runtime scope. Bound with scoped(), so every request and every job starts empty.
 */
final class Context
{
    private int|string|null $team = null;

    private ?string $scope = null;

    public function setTeam(int|string|Model|null $team): void
    {
        if ($team instanceof Model) {
            $team = $team->getKey();
        }

        if ($team !== null && !Settings::teamsEnabled()) {
            throw SentinelException::teamsDisabled();
        }

        $this->team = $team;
    }

    public function team(): int|string|null
    {
        return $this->team;
    }

    /** The current team, required when teams are enabled; always null when they are not. */
    public function requiredTeam(): int|string|null
    {
        if (Settings::teamsEnabled() && $this->team === null) {
            throw SentinelException::teamRequired();
        }

        return $this->team;
    }

    public function useScope(string|BackedEnum|null $scope): void
    {
        $this->scope = $scope instanceof BackedEnum ? (string) $scope->value : $scope;
    }

    public function runtimeScope(): ?string
    {
        return $this->scope;
    }

    public function scope(): string
    {
        return $this->scope ?? Settings::defaultScope();
    }
}
