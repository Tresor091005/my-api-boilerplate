<?php

declare(strict_types=1);

namespace Lahatre\Sale\Exceptions;

use Lahatre\Shared\Exceptions\AssertionException;

/**
 * A sale refused. The messages name what blocks, since the context is hidden in production.
 */
final class SaleException extends AssertionException
{
    private const int LISTED_ITEMS = 3;

    public static function customerUnavailable(string $customerId): self
    {
        return new self(
            __('sale::exceptions.customer_unavailable'),
            ['customer_id' => $customerId],
        );
    }

    public static function customerInactive(string $customerId, string $customerName): self
    {
        return new self(
            __('sale::exceptions.customer_inactive', ['customer' => $customerName]),
            ['customer_id' => $customerId],
        );
    }

    /** @param list<string> $labels "SKU (unit)" of each line sold at another level */
    public static function priceLevelImposed(string $customerName, string $customerPriceLevelId, array $labels): self
    {
        return new self(
            __('sale::exceptions.price_level_imposed', ['customer' => $customerName, 'items' => self::listed($labels)]),
            ['customer_price_level_id' => $customerPriceLevelId, 'items' => $labels],
        );
    }

    /** @param list<string> $labels */
    public static function priceLevelsUnavailable(array $labels): self
    {
        return new self(
            __('sale::exceptions.price_levels_unavailable', ['items' => self::listed($labels)]),
            ['items' => $labels],
        );
    }

    public static function priceLevelOutsideFunctionalCurrency(string $priceLevelName, string $currencyCode, string $functionalCurrencyCode): self
    {
        return new self(
            __('sale::exceptions.price_level_outside_functional_currency', [
                'level'      => $priceLevelName,
                'currency'   => $currencyCode,
                'functional' => $functionalCurrencyCode,
            ]),
            ['currency_code' => $currencyCode, 'functional_currency_code' => $functionalCurrencyCode],
        );
    }

    /** @param list<int> $positions line numbers, from 1 */
    public static function itemsUnavailable(array $positions): self
    {
        return new self(
            __('sale::exceptions.items_unavailable', ['lines' => self::listed(array_map(strval(...), $positions))]),
            ['positions' => $positions],
        );
    }

    /** @param list<string> $labels "SKU (unit)" of each line */
    public static function itemsInactive(array $labels): self
    {
        return new self(
            __('sale::exceptions.items_inactive', ['items' => self::listed($labels)]),
            ['items' => $labels],
        );
    }

    /** @param list<string> $labels */
    public static function servicesNotSold(array $labels): self
    {
        return new self(
            __('sale::exceptions.services_not_sold', ['items' => self::listed($labels)]),
            ['items' => $labels],
        );
    }

    /** @param list<string> $labels */
    public static function unitsOutsideItemGroup(array $labels): self
    {
        return new self(
            __('sale::exceptions.units_outside_item_group', ['items' => self::listed($labels)]),
            ['items' => $labels],
        );
    }

    /** @param list<string> $labels "SKU (unit) at level" of each line */
    public static function pricesMissing(array $labels): self
    {
        return new self(
            __('sale::exceptions.prices_missing', ['items' => self::listed($labels)]),
            ['items' => $labels],
        );
    }

    /** @param list<string> $labels "SKU (unit) at level" of each line */
    public static function pricesChanged(array $labels): self
    {
        return new self(
            __('sale::exceptions.prices_changed', ['items' => self::listed($labels)]),
            ['items' => $labels],
        );
    }

    /** @param list<string> $labels */
    public static function linesDuplicated(array $labels): self
    {
        return new self(
            __('sale::exceptions.lines_duplicated', ['items' => self::listed($labels)]),
            ['items' => $labels],
        );
    }

    public static function lineAmountTooLarge(string $label): self
    {
        return new self(
            __('sale::exceptions.line_amount_too_large', ['item' => $label]),
            ['item' => $label],
        );
    }

    public static function totalTooLarge(): self
    {
        return new self(__('sale::exceptions.total_too_large'));
    }

    public static function notDraft(string $number, string $status): self
    {
        return new self(
            __('sale::exceptions.not_draft', ['number' => $number, 'status' => $status]),
            ['number' => $number, 'status' => $status],
        );
    }

    public static function draftOfAnotherMember(string $number): self
    {
        return new self(
            __('sale::exceptions.draft_of_another_member', ['number' => $number]),
            ['number' => $number],
        );
    }

    public static function versionChanged(string $number, int $currentVersion, int $sentVersion): self
    {
        return new self(
            __('sale::exceptions.version_changed', ['number' => $number]),
            ['number' => $number, 'current_version' => $currentVersion, 'sent_version' => $sentVersion],
        );
    }

    /** @param list<string> $allowedEvents the gestures the status allows */
    public static function gestureNotAllowed(string $number, string $status, string $event, array $allowedEvents): self
    {
        $key = $allowedEvents === [] ? 'sale::exceptions.gesture_not_allowed_final' : 'sale::exceptions.gesture_not_allowed';

        return new self(
            __($key, ['number' => $number, 'status' => $status, 'event' => $event, 'events' => implode(', ', $allowedEvents)]),
            ['number' => $number, 'status' => $status, 'event' => $event, 'allowed_events' => $allowedEvents],
        );
    }

    public static function creditToWalkInCustomer(string $customerId, int $requiredPaymentPercent): self
    {
        return new self(
            __('sale::exceptions.credit_to_walk_in_customer'),
            ['customer_id' => $customerId, 'required_payment_percent' => $requiredPaymentPercent],
        );
    }

    public static function paymentDueDateMissing(string $number, int $requiredPaymentPercent): self
    {
        return new self(
            __('sale::exceptions.payment_due_date_missing', ['number' => $number]),
            ['number' => $number, 'required_payment_percent' => $requiredPaymentPercent],
        );
    }

    /** @param string $dueDate Y-m-d */
    public static function paymentDueDatePassed(string $number, string $dueDate): self
    {
        return new self(
            __('sale::exceptions.payment_due_date_passed', ['number' => $number, 'date' => $dueDate]),
            ['number' => $number, 'payment_due_date' => $dueDate],
        );
    }

    /** @param list<string> $labels "SKU (unit)" of each line whose amounts changed */
    public static function amountsChanged(string $number, array $labels): self
    {
        return new self(
            __('sale::exceptions.amounts_changed', [
                'number' => $number,
                'items'  => self::listed($labels),
            ]),
            ['number' => $number, 'items' => $labels],
        );
    }

    /** @param list<string> $labels "SKU (unit)" of each line sent with sources */
    public static function sourcesNotAccepted(string $mode, array $labels): self
    {
        return new self(
            __('sale::exceptions.sources_not_accepted', ['mode' => $mode, 'items' => self::listed($labels)]),
            ['mode' => $mode, 'items' => $labels],
        );
    }

    /** @param list<string> $labels "SKU (unit)" of each line sent with preferred sources */
    public static function preferredSourcesNotAccepted(string $mode, array $labels): self
    {
        return new self(
            __('sale::exceptions.preferred_sources_not_accepted', ['mode' => $mode, 'items' => self::listed($labels)]),
            ['mode' => $mode, 'items' => $labels],
        );
    }

    /** @param list<string> $labels "SKU (unit)" of each line whose item does not track stock */
    public static function sourcesOnUntrackedItems(array $labels): self
    {
        return new self(
            __('sale::exceptions.sources_on_untracked_items', ['items' => self::listed($labels)]),
            ['items' => $labels],
        );
    }

    /** @param list<string> $stockLocationIds */
    public static function warehousesUnavailable(array $stockLocationIds): self
    {
        return new self(
            __('sale::exceptions.warehouses_unavailable', ['count' => count($stockLocationIds)]),
            ['stock_location_ids' => $stockLocationIds],
        );
    }

    /** @param list<string> $labels "SKU (unit)" of each line whose sources exceed its quantity */
    public static function sourcesExceedLines(array $labels): self
    {
        return new self(
            __('sale::exceptions.sources_exceed_lines', ['items' => self::listed($labels)]),
            ['items' => $labels],
        );
    }

    /** @param list<string> $labels "SKU (unit)" of each line whose preferred sources exceed its quantity */
    public static function preferredSourcesExceedLines(array $labels): self
    {
        return new self(
            __('sale::exceptions.preferred_sources_exceed_lines', ['items' => self::listed($labels)]),
            ['items' => $labels],
        );
    }

    /** @param list<string> $labels "SKU (unit)" of each tracked line whose sources do not add up to its quantity */
    public static function sourcesIncomplete(string $number, array $labels): self
    {
        return new self(
            __('sale::exceptions.sources_incomplete', ['number' => $number, 'items' => self::listed($labels)]),
            ['number' => $number, 'items' => $labels],
        );
    }

    /**
     * Quantities are in the unit each line is sold in; `blocked` marks goods the sale itself blocked.
     *
     * @param  list<array{position: int, item: string, stock_location_id: string, requested: string, available: string, unit_code: string, blocked: bool}>  $shortages
     */
    public static function stockShort(string $number, array $shortages): self
    {
        $labels = array_map(fn (array $shortage): string => __('sale::exceptions.stock_shortage', [
            'item'      => $shortage['item'],
            'requested' => $shortage['requested'],
            'available' => $shortage['available'],
        ]), $shortages);

        return new self(
            __('sale::exceptions.stock_short', ['number' => $number, 'items' => self::listed($labels)]),
            ['number' => $number, 'shortages' => $shortages],
        );
    }

    public static function sourcesNotChangeable(string $number, string $status): self
    {
        return new self(
            __('sale::exceptions.sources_not_changeable', ['number' => $number, 'status' => $status]),
            ['number' => $number, 'status' => $status],
        );
    }

    public static function sourcesDecidedByFulfillments(string $number): self
    {
        return new self(
            __('sale::exceptions.sources_decided_by_fulfillments', ['number' => $number]),
            ['number' => $number],
        );
    }

    /** @param list<string> $labels "SKU (unit)" of each line whose new sources drop what a source delivered or a ready fulfillment holds */
    public static function committedSourcesDropped(string $number, array $labels): self
    {
        return new self(
            __('sale::exceptions.committed_sources_dropped', ['number' => $number, 'items' => self::listed($labels)]),
            ['number' => $number, 'items' => $labels],
        );
    }

    public static function fulfillmentsNotTaken(string $number, string $mode): self
    {
        return new self(
            __('sale::exceptions.fulfillments_not_taken', ['number' => $number, 'mode' => $mode]),
            ['number' => $number, 'mode' => $mode],
        );
    }

    public static function saleNotActive(string $number, string $status): self
    {
        return new self(
            __('sale::exceptions.sale_not_active', ['number' => $number, 'status' => $status]),
            ['number' => $number, 'status' => $status],
        );
    }

    public static function fulfillmentNotInStatus(string $number, string $status, string $expected): self
    {
        return new self(
            __('sale::exceptions.fulfillment_not_in_status', ['number' => $number, 'status' => $status, 'expected' => $expected]),
            ['number' => $number, 'status' => $status, 'expected' => $expected],
        );
    }

    /** @param list<string> $labels "SKU (unit)" of each line whose item tracks stock but names no warehouse */
    public static function fulfillmentWarehousesMissing(array $labels): self
    {
        return new self(
            __('sale::exceptions.fulfillment_warehouses_missing', ['items' => self::listed($labels)]),
            ['items' => $labels],
        );
    }

    /** @param list<string> $labels "SKU (unit)" of each line taken from a warehouse that is not one of its sources */
    public static function fulfillmentOutsideSources(array $labels): self
    {
        return new self(
            __('sale::exceptions.fulfillment_outside_sources', ['items' => self::listed($labels)]),
            ['items' => $labels],
        );
    }

    /** @param list<string> $labels "SKU (unit)" of each line asked for more than it has left to deliver */
    public static function fulfillmentExceedsLeft(array $labels): self
    {
        return new self(
            __('sale::exceptions.fulfillment_exceeds_left', ['items' => self::listed($labels)]),
            ['items' => $labels],
        );
    }

    /** @param list<string> $labels "SKU (unit)" of each line declared lost beyond what it hands over */
    public static function lossExceedsLines(string $number, array $labels): self
    {
        return new self(
            __('sale::exceptions.loss_exceeds_lines', ['number' => $number, 'items' => self::listed($labels)]),
            ['number' => $number, 'items' => $labels],
        );
    }

    /** @param list<string> $labels "SKU (unit)" of each line whose loss names a lot it did not take, or less of it than is lost */
    public static function lossOutsideLots(string $number, array $labels): self
    {
        return new self(
            __('sale::exceptions.loss_outside_lots', ['number' => $number, 'items' => self::listed($labels)]),
            ['number' => $number, 'items' => $labels],
        );
    }

    public static function returnsNotTaken(string $number, string $mode): self
    {
        return new self(
            __('sale::exceptions.returns_not_taken', ['number' => $number, 'mode' => $mode]),
            ['number' => $number, 'mode' => $mode],
        );
    }

    public static function returnNotInStatus(string $number, string $status, string $expected): self
    {
        return new self(
            __('sale::exceptions.return_not_in_status', ['number' => $number, 'status' => $status, 'expected' => $expected]),
            ['number' => $number, 'status' => $status, 'expected' => $expected],
        );
    }

    /** @param list<string> $labels "SKU (unit)" of each line whose item tracks stock but names no warehouse */
    public static function returnWarehousesMissing(array $labels): self
    {
        return new self(
            __('sale::exceptions.return_warehouses_missing', ['items' => self::listed($labels)]),
            ['items' => $labels],
        );
    }

    /** @param list<string> $labels "SKU (unit)" of each line taking back more than the customer still has, or than the delivery or lot it names gave */
    public static function returnExceedsDelivered(array $labels): self
    {
        return new self(
            __('sale::exceptions.return_exceeds_delivered', ['items' => self::listed($labels)]),
            ['items' => $labels],
        );
    }

    /** @param list<string> $labels "SKU (unit)" of each line that would count more than it sold, or whose returned goods are held */
    public static function returnDeliveredAgain(string $number, array $labels): self
    {
        return new self(
            __('sale::exceptions.return_delivered_again', ['number' => $number, 'items' => self::listed($labels)]),
            ['number' => $number, 'items' => $labels],
        );
    }

    /** @param list<string> $labels "SKU (unit)" of each line the return would give more sources than it may have */
    public static function returnSourcesFull(int $max, array $labels): self
    {
        return new self(
            __('sale::exceptions.return_sources_full', ['max' => $max, 'items' => self::listed($labels)]),
            ['max' => $max, 'items' => $labels],
        );
    }

    public static function returnGoodsUsed(string $number): self
    {
        return new self(
            __('sale::exceptions.return_goods_used', ['number' => $number]),
            ['number' => $number],
        );
    }

    /** @param list<string> $returnNumbers */
    public static function fulfillmentReturned(string $number, array $returnNumbers): self
    {
        return new self(
            __('sale::exceptions.fulfillment_returned', ['number' => $number, 'returns' => self::listed($returnNumbers)]),
            ['number' => $number, 'returns' => $returnNumbers],
        );
    }

    public static function stockMoved(string $number): self
    {
        return new self(
            __('sale::exceptions.stock_moved', ['number' => $number]),
            ['number' => $number],
        );
    }

    /** @param list<string> $labels */
    private static function listed(array $labels): string
    {
        $shown = implode(', ', array_slice($labels, 0, self::LISTED_ITEMS));
        $hidden = count($labels) - self::LISTED_ITEMS;

        return $hidden > 0 ? __('sale::exceptions.and_more', ['list' => $shown, 'count' => $hidden]) : $shown;
    }

    /**
     * @param  list<array{item: string, price_level_name: string, approved_unit_amount: string, current_price_level_name: string, current_unit_amount: string}>  $changes
     */
    public static function pricesChangedSinceApproval(string $number, array $changes): self
    {
        return new self(
            __('sale::exceptions.prices_changed_since_approval', ['number' => $number, 'items' => self::listed(self::priceChanges($changes, 'approved'))]),
            ['number' => $number, 'price_changes' => $changes],
        );
    }

    /**
     * A price moved before the sale was approved: the sale takes the new one.
     *
     * @param  list<array{item: string, price_level_name: string, approved_unit_amount: string, current_price_level_name: string, current_unit_amount: string}>  $changes  `approved_unit_amount` is the price the draft holds
     */
    public static function pricesChangedSinceDraft(string $number, array $changes): self
    {
        return new self(
            __('sale::exceptions.prices_changed_since_draft', ['number' => $number, 'items' => self::listed(self::priceChanges($changes, 'written'))]),
            ['number' => $number, 'price_changes' => $changes],
        );
    }

    /**
     * @param  list<array{item: string, price_level_name: string, approved_unit_amount: string, current_price_level_name: string, current_unit_amount: string}>  $changes
     * @param  'approved'|'written'  $held  what the price the sale holds is called
     * @return list<string>
     */
    private static function priceChanges(array $changes, string $held): array
    {
        return array_map(fn (array $change): string => __(
            $change['current_price_level_name'] === $change['price_level_name'] ? "sale::exceptions.price_change_{$held}" : "sale::exceptions.price_change_{$held}_with_level",
            [
                'line'    => __('sale::exceptions.priced_line', ['line' => $change['item'], 'level' => $change['price_level_name']]),
                'held'    => $change['approved_unit_amount'],
                'current' => $change['current_unit_amount'],
                'level'   => $change['current_price_level_name'],
            ],
        ), $changes);
    }

    /** Wraps a refusal met while confirming a locked sale; `blocked_by` keeps that refusal's code. */
    public static function confirmationBlocked(string $number, self $obstacle): self
    {
        return new self(
            __('sale::exceptions.confirmation_blocked', ['number' => $number, 'reason' => $obstacle->getMessage()]),
            ['number' => $number, 'blocked_by' => $obstacle->errorCode(), ...$obstacle->context()],
        );
    }

    private function __construct(string $message, array $context = [])
    {
        parent::__construct($message, $context);
    }
}
