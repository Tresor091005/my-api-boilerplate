<?php

declare(strict_types=1);

namespace Lahatre\Sale\Services\Fulfillment;

use Lahatre\Inventory\Enums\TransactionType;
use Lahatre\Sale\Enums\SaleStatus;
use Lahatre\Sale\Models\Fulfillment;
use Lahatre\Sale\Models\Sale;

/** The goods leave the stock at confirmation, from the sources the seller set. */
final readonly class CounterFlow implements FulfillmentFlow
{
    public function sellerWritesSources(): bool
    {
        return true;
    }

    public function acceptsPreferredSources(): bool
    {
        return false;
    }

    public function confirmationTransactionType(): TransactionType
    {
        return TransactionType::Out;
    }

    public function deliversAtConfirmation(): bool
    {
        return true;
    }

    public function holdsGoods(): bool
    {
        return false;
    }

    public function takesFulfillments(): bool
    {
        return false;
    }

    public function fulfillmentsTakeFromSources(): bool
    {
        return false;
    }

    public function blockReference(Sale $sale, Fulfillment $fulfillment): null
    {
        return null;
    }

    public function outReference(Sale $sale, Fulfillment $fulfillment): Sale
    {
        return $sale;
    }

    public function canChangeSources(Sale $sale): bool
    {
        return in_array($sale->status, [SaleStatus::WaitingApproval, SaleStatus::Approved], true);
    }
}
