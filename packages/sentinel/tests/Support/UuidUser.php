<?php

declare(strict_types=1);

namespace Lahatre\Sentinel\Tests\Support;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Lahatre\Sentinel\Traits\HasRoles;

class UuidUser extends Model
{
    use HasRoles;
    use HasUuids;

    protected $table = 'uuid_users';

    protected $guarded = [];
}
