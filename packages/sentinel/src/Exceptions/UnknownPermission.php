<?php

declare(strict_types=1);

namespace Lahatre\Sentinel\Exceptions;

use LogicException;

/**
 * Thrown outside production when a check names a permission missing from the catalog of its scope:
 * a typo or a catalog not yet created, not a refusal.
 */
final class UnknownPermission extends LogicException
{
    public function __construct(public readonly string $permission, public readonly string $scope)
    {
        parent::__construct(__('sentinel::exceptions.unknown_permission', ['name' => $permission, 'scope' => $scope]));
    }
}
