<?php

declare(strict_types=1);

namespace Lahatre\Sale\Services\Fulfillment;

use Lahatre\Sale\Models\Fulfillment;
use Lahatre\Sale\Models\Sale;

/**
 * Nothing moves at confirmation; each fulfillment decides where its goods
 * leave from, and the sources record what left.
 */
final readonly class ProgressBillingFlow implements FulfillmentFlow
{
    public function sellerWritesSources(): bool
    {
        return false;
    }

    public function acceptsPreferredSources(): bool
    {
        return true;
    }

    public function confirmationTransactionType(): null
    {
        return null;
    }

    public function deliversAtConfirmation(): bool
    {
        return false;
    }

    public function holdsGoods(): bool
    {
        return false;
    }

    public function takesFulfillments(): bool
    {
        return true;
    }

    public function fulfillmentsTakeFromSources(): bool
    {
        return false;
    }

    public function blockReference(Sale $sale, Fulfillment $fulfillment): Fulfillment
    {
        return $fulfillment;
    }

    public function outReference(Sale $sale, Fulfillment $fulfillment): Fulfillment
    {
        return $fulfillment;
    }

    public function canChangeSources(Sale $sale): bool
    {
        return false;
    }
}
