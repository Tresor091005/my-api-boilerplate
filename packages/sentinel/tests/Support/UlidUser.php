<?php

declare(strict_types=1);

namespace Lahatre\Sentinel\Tests\Support;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Lahatre\Sentinel\Traits\HasRoles;

class UlidUser extends Model
{
    use HasRoles;
    use HasUlids;

    protected $table = 'ulid_users';

    protected $guarded = [];
}
