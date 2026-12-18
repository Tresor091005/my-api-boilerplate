<?php

declare(strict_types=1);

namespace Lahatre\Shared\Models;

use Illuminate\Foundation\Auth\User as BaseAuthenticatable;
use Illuminate\Notifications\Notifiable;
use Lahatre\Shared\Traits\SharedTraits;
use Laravel\Sanctum\HasApiTokens;

/**
 * @property string $id
 * @property string $email
 */
abstract class Authenticatable extends BaseAuthenticatable
{
    use HasApiTokens, Notifiable;
    use SharedTraits;
}
