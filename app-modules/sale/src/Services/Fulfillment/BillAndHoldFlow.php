<?php

declare(strict_types=1);

namespace Lahatre\Sale\Services\Fulfillment;

use Lahatre\Inventory\Enums\TransactionType;
use Lahatre\Sale\Enums\SaleStatus;
use Lahatre\Sale\Models\Fulfillment;
use Lahatre\Sale\Models\Sale;

/** The goods are blocked for the sale at confirmation, from its sources, and leave as fulfillments complete. */
final readonly class BillAndHoldFlow implements FulfillmentFlow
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
        return TransactionType::Block;
    }

    public function deliversAtConfirmation(): bool
    {
        return false;
    }

    public function holdsGoods(): bool
    {
        return true;
    }

    public function takesFulfillments(): bool
    {
        return true;
    }

    public function fulfillmentsTakeFromSources(): bool
    {
        return true;
    }

    /** The sale blocked the goods at confirmation. */
    public function blockReference(Sale $sale, Fulfillment $fulfillment): null
    {
        return null;
    }

    public function outReference(Sale $sale, Fulfillment $fulfillment): Sale
    {
        return $sale;
    }

    /** An active sale changes only what is not delivered yet. */
    public function canChangeSources(Sale $sale): bool
    {
        return in_array($sale->status, [SaleStatus::WaitingApproval, SaleStatus::Approved, SaleStatus::Active], true);
    }
}
