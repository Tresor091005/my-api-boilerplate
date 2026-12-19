<?php

declare(strict_types=1);

namespace Lahatre\Iam\Enums;

/** How a sign-in session proved who the user is. */
enum AuthenticationMethod: string
{
    case EmailOtp = 'email_otp';
    case Google = 'google';
    case EmailInvitation = 'email_invitation';
}
