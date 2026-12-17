<?php

declare(strict_types=1);

namespace Lahatre\Sentinel\Tests\Support;

use Lahatre\Sentinel\Models\Role;

class CustomRole extends Role
{
    public function label(): string
    {
        return 'custom:'.$this->name;
    }
}
