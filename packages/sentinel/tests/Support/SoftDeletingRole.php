<?php

declare(strict_types=1);

namespace Lahatre\Sentinel\Tests\Support;

use Illuminate\Database\Eloquent\SoftDeletes;
use Lahatre\Sentinel\Models\Role;

class SoftDeletingRole extends Role
{
    use SoftDeletes;
}
