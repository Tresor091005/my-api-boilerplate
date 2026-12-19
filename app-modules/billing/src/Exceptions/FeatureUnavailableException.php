<?php

declare(strict_types=1);

namespace Lahatre\Billing\Exceptions;

use Lahatre\Shared\Exceptions\AssertionException;

final class FeatureUnavailableException extends AssertionException
{
    public static function disabled(string $featureKey): self
    {
        return new self(__('billing::exceptions.feature_unavailable.disabled'), ['feature_key' => $featureKey]);
    }

    public static function noSubscription(string $featureKey): self
    {
        return new self(__('billing::exceptions.feature_unavailable.no_subscription'), ['feature_key' => $featureKey]);
    }

    public static function suspended(string $featureKey): self
    {
        return new self(__('billing::exceptions.feature_unavailable.suspended'), ['feature_key' => $featureKey]);
    }

    public static function notInPlan(string $featureKey): self
    {
        return new self(__('billing::exceptions.feature_unavailable.not_in_plan'), ['feature_key' => $featureKey]);
    }

    public static function limitReached(string $featureKey, int $allowance, int $currentQuantity): self
    {
        return new self(__('billing::exceptions.feature_unavailable.limit_reached', ['allowance' => $allowance]), [
            'feature_key'      => $featureKey,
            'allowance'        => $allowance,
            'current_quantity' => $currentQuantity,
        ]);
    }

    /** @param  list<string>  $allowedValues */
    public static function valueNotInPlan(string $featureKey, string $value, array $allowedValues): self
    {
        return new self(__('billing::exceptions.feature_unavailable.value_not_in_plan'), [
            'feature_key' => $featureKey,
            'value'       => $value,
            'values'      => $allowedValues,
        ]);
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
