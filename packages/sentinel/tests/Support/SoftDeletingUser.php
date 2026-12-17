<?php

declare(strict_types=1);

namespace Lahatre\Sentinel\Tests\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Lahatre\Sentinel\Traits\HasRoles;
use Lahatre\Sentinel\Traits\UsesConfiguredKey;

class SoftDeletingUser extends Model
{
    use HasRoles;
    use SoftDeletes;
    use UsesConfiguredKey;

    protected $table = 'users';

    protected $guarded = [];
}
