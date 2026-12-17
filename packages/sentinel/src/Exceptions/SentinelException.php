<?php

declare(strict_types=1);

namespace Lahatre\Sentinel\Exceptions;

use DateTimeInterface;
use LogicException;

/**
 * Thrown when the package is misused: a write with bad input, a check or write without a team, a role
 * created against the team rules. It signals a coding mistake.
 */
final class SentinelException extends LogicException
{
    public static function unknownRole(string $name, string $scope): self
    {
        return new self(__('sentinel::exceptions.unknown_role', ['name' => $name, 'scope' => $scope]));
    }

    public static function wrongScope(string $kind, string $name, string $actual, string $expected): self
    {
        return new self(__('sentinel::exceptions.wrong_scope', [
            'kind'     => $kind,
            'name'     => $name,
            'actual'   => $actual,
            'expected' => $expected,
        ]));
    }

    public static function roleOfAnotherTeam(string $name): self
    {
        return new self(__('sentinel::exceptions.role_of_another_team', ['name' => $name]));
    }

    public static function teamRequired(): self
    {
        return new self(__('sentinel::exceptions.team_required'));
    }

    public static function teamsDisabled(): self
    {
        return new self(__('sentinel::exceptions.teams_disabled'));
    }

    public static function roleTeamRequired(): self
    {
        return new self(__('sentinel::exceptions.role_team_required'));
    }

    /** @param 'global'|'team' $other */
    public static function roleNameTaken(string $name, string $other, string $scope): self
    {
        return new self(__('sentinel::exceptions.role_name_taken', ['name' => $name, 'other' => $other, 'scope' => $scope]));
    }

    public static function expiryNotInFuture(DateTimeInterface $expiresAt): self
    {
        return new self(__('sentinel::exceptions.expiry_not_in_future', ['date' => $expiresAt->format(DATE_ATOM)]));
    }

    public static function invalidPermissionName(string $name): self
    {
        return new self(__('sentinel::exceptions.invalid_permission_name', ['name' => $name]));
    }

    public static function invalidValue(string $kind, string $type): self
    {
        return new self(__('sentinel::exceptions.invalid_value', ['kind' => $kind, 'type' => $type]));
    }

    public static function invalidKeyType(string $type): self
    {
        return new self(__('sentinel::exceptions.invalid_key_type', ['type' => $type]));
    }
}
