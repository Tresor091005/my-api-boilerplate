<?php

declare(strict_types=1);

namespace Lahatre\Sentinel\Tests\Support;

use Illuminate\Database\Eloquent\SoftDeletes;
use Lahatre\Sentinel\Models\Permission;

class SoftDeletingPermission extends Permission
{
    use SoftDeletes;
}
