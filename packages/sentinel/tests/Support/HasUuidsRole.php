<?php

declare(strict_types=1);

namespace Lahatre\Sentinel\Tests\Support;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Lahatre\Sentinel\Models\Role;

class HasUuidsRole extends Role
{
    use HasUuids;
}
