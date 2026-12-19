<?php

declare(strict_types=1);

namespace Lahatre\Billing\Exceptions;

use Lahatre\Shared\Exceptions\AssertionException;

final class SubscriptionRequiredException extends AssertionException
{
    public static function noSubscription(): self
    {
        return new self(__('billing::exceptions.subscription_required.no_subscription'));
    }

    public static function suspended(): self
    {
        return new self(__('billing::exceptions.subscription_required.suspended'));
    }

    /** The client offers a plan instead of fixing its input. */
    public function status(): int
    {
        return 403;
    }

    private function __construct(string $message, array $context = [])
    {
        parent::__construct($message, $context);
    }
}
