<?php

declare(strict_types=1);

namespace Lahatre\Sentinel\Tests\Support;

use Illuminate\Database\Eloquent\Model;
use Lahatre\Sentinel\Traits\HasRoles;
use Lahatre\Sentinel\Traits\UsesConfiguredKey;

class User extends Model
{
    use HasRoles;
    use UsesConfiguredKey;

    protected $table = 'users';

    protected $guarded = [];
}
