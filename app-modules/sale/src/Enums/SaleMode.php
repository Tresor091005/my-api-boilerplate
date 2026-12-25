<?php

declare(strict_types=1);

namespace Lahatre\Sale\Enums;

use Lahatre\Sale\Services\Fulfillment\BillAndHoldFlow;
use Lahatre\Sale\Services\Fulfillment\CounterFlow;
use Lahatre\Sale\Services\Fulfillment\FulfillmentFlow;
use Lahatre\Sale\Services\Fulfillment\ProgressBillingFlow;

/** A sale never sets its invoicing or delivery itself; its mode decides both. */
enum SaleMode: string
{
    case Counter = 'counter';
    case BillAndHold = 'bill_and_hold';
    case ProgressBilling = 'progress_billing';

    public function invoicing(): SaleInvoicing
    {
        return match ($this) {
            self::Counter, self::BillAndHold => SaleInvoicing::InvoiceOnConfirmation,
            self::ProgressBilling            => SaleInvoicing::InvoiceOnFulfillment,
        };
    }

    public function delivery(): SaleDelivery
    {
        return match ($this) {
            self::Counter                            => SaleDelivery::Immediate,
            self::BillAndHold, self::ProgressBilling => SaleDelivery::Deferred,
        };
    }

    /** The mode a sale goes on in once goods came back: handed over at once, it had no way to owe them again. */
    public function onceReturned(): self
    {
        return $this === self::Counter ? self::BillAndHold : $this;
    }

    /** How the goods of a sale in this mode leave the stock. */
    public function flow(): FulfillmentFlow
    {
        return match ($this) {
            self::Counter         => new CounterFlow,
            self::BillAndHold     => new BillAndHoldFlow,
            self::ProgressBilling => new ProgressBillingFlow,
        };
    }
}
