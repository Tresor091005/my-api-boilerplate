<?php

declare(strict_types=1);

namespace Lahatre\Sale\Services;

use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Lahatre\Customer\Models\Customer;
use Lahatre\Organization\Contracts\OrganizationInterface;
use Lahatre\Sale\Assertions\SaleAssertion;
use Lahatre\Sale\Data\SaleSourcesData;
use Lahatre\Sale\Data\SaleTransitionContext;
use Lahatre\Sale\Enums\SaleApprovalReason;
use Lahatre\Sale\Enums\SaleEvent;
use Lahatre\Sale\Enums\SaleStatus;
use Lahatre\Sale\Exceptions\SaleException;
use Lahatre\Sale\Models\Sale;
use Lahatre\Sale\Models\SaleLine;
use Lahatre\Sale\Models\SaleTransition;
use Lahatre\Shared\StateMachine\StateMachine;
use Lahatre\Shared\StateMachine\StateMachineValue;
use Lahatre\Shared\StateMachine\TransitionFailure;
use Lahatre\Tax\Exceptions\TaxException;

final readonly class SaleWorkflowService
{
    public function __construct(
        private StateMachine $saleStateMachine,
        private SaleAssertion $saleAssertion,
        private SaleCalculationService $saleCalculationService,
        private SaleSourceService $saleSourceService,
        private FulfillmentService $fulfillmentService,
        private OrganizationInterface $organizationInterface,
    ) {}

    /**
     * Validates a draft into `approved`, or `waiting_approval` when the approval is not the actor's to give.
     * Leaving the draft, the sale is checked again against today's catalog, taxes and stock.
     *
     * @throws SaleException If the sale is not a draft, changed since it was read, its customer may no longer buy, it is a credit refused (walk-in customer, no due date, a past due date), a line is no longer sellable or its price or amounts moved, or its sources do not cover its lines from the stock there is now.
     * @throws TaxException If the taxes of a line cannot be calculated.
     */
    public function validate(Sale $sale, int $version, bool $actorMayApprove): Sale
    {
        return $this->withLockedSale($sale, function (Sale $sale, string $organizationId) use ($version, $actorMayApprove): void {
            $this->assertGestureAllowed($sale, SaleEvent::Validate);
            $this->saleAssertion->assertVersionCurrent($sale, $version);
            $customer = $this->buyingCustomer($sale, $organizationId);
            $this->settleApproval($sale, $organizationId, $customer);
            $this->assertStillSellable($sale, $organizationId);
            $this->saleSourceService->assertSourcesCoverSale($sale, $organizationId);

            $this->move($sale, SaleEvent::Validate, $this->context($sale, $actorMayApprove));
        });
    }

    /**
     * Approves a sale waiting for approval, checked again like at validation: an approval is never
     * given on prices the catalog no longer holds.
     *
     * @throws SaleException If the sale is not waiting for approval, its customer may no longer buy, a credit's due date has passed, a line is no longer sellable or its price or amounts moved, or its sources do not cover its lines from the stock there is now.
     * @throws TaxException If the taxes of a line cannot be calculated.
     */
    public function approve(Sale $sale): Sale
    {
        return $this->withLockedSale($sale, function (Sale $sale, string $organizationId): void {
            $this->assertGestureAllowed($sale, SaleEvent::Approve);
            $this->buyingCustomer($sale, $organizationId);
            $this->assertDueDateCurrent($sale, $organizationId);
            $this->assertStillSellable($sale, $organizationId);
            $this->saleSourceService->assertSourcesCoverSale($sale, $organizationId);
            $this->move($sale, SaleEvent::Approve, $this->context($sale, true));
        });
    }

    /** @throws SaleException If the sale is not waiting for approval. */
    public function reject(Sale $sale, string $reason): Sale
    {
        return $this->withLockedSale($sale, function (Sale $sale) use ($reason): void {
            $this->move($sale, SaleEvent::Reject, $this->context($sale, true), $reason);
        });
    }

    /**
     * Takes a rejected or approved sale back to `draft`, losing the approval.
     *
     * @throws SaleException If the sale is neither rejected nor approved.
     */
    public function reopen(Sale $sale): Sale
    {
        return $this->withLockedSale($sale, function (Sale $sale): void {
            $this->backToDraft($sale, SaleEvent::Reopen);
        });
    }

    /** @throws SaleException If the sale is already confirmed, abandoned or cancelled. */
    public function abandon(Sale $sale, ?string $reason): Sale
    {
        return $this->withLockedSale($sale, function (Sale $sale) use ($reason): void {
            $this->move($sale, SaleEvent::Abandon, $this->context($sale, false), $reason);
        });
    }

    /**
     * Confirms an approved sale after recalculating it at its approved prices with today's catalog and taxes; it becomes `active`.
     * Creates no invoice. The mode decides what the stock does: everything handed over (`counter`), blocked for the sale
     * (`bill_and_hold`), or nothing yet (`progress_billing`).
     *
     * @param  bool  $keepApprovedPrices  whether to sell at the approved prices when the catalog prices moved since
     *
     * @throws SaleException If the sale is not approved, a credit's due date has passed, something is no longer sellable, a catalog price moved and the approved prices are not kept, its amounts changed, or the stock no longer covers its sources.
     * @throws TaxException If the taxes of a line cannot be calculated.
     */
    public function confirm(Sale $sale, bool $keepApprovedPrices = false): Sale
    {
        return $this->withLockedSale($sale, function (Sale $sale, string $organizationId) use ($keepApprovedPrices): void {
            $this->assertGestureAllowed($sale, SaleEvent::Confirm);

            try {
                $this->assertDueDateCurrent($sale, $organizationId);
            } catch (SaleException $obstacle) {
                throw SaleException::confirmationBlocked($sale->number, $obstacle);
            }
            $this->assertStillSellable($sale, $organizationId, $keepApprovedPrices);

            $transitionId = (string) Str::uuid7();
            try {
                $this->moveStockAtConfirmation($sale, $transitionId, $organizationId);
            } catch (SaleException $obstacle) {
                throw SaleException::confirmationBlocked($sale->number, $obstacle);
            }

            $sale->confirmed_at = now();

            $this->move($sale, SaleEvent::Confirm, $this->context($sale, false), transitionId: $transitionId);
        });
    }

    /**
     * Replaces the sources of the lines sent, all at once, and nothing else: the sale keeps its
     * approval. Checked like at validation, the stock included.
     *
     * @throws SaleException If the mode decides sources on each fulfillment, the status no longer allows a change, or the new sources are refused.
     */
    public function changeSources(Sale $sale, SaleSourcesData $data): Sale
    {
        return $this->withLockedSale($sale, function (Sale $sale, string $organizationId) use ($data): void {
            $flow = $sale->mode->flow();
            if (!$flow->sellerWritesSources()) {
                throw SaleException::sourcesDecidedByFulfillments($sale->number);
            }
            if (!$flow->canChangeSources($sale)) {
                throw SaleException::sourcesNotChangeable($sale->number, $sale->status->value);
            }

            $lines = $this->saleSourceService->linesWithSources($sale, $organizationId);
            $transitionId = (string) Str::uuid7();

            if ($sale->status === SaleStatus::Active) {
                $this->saleSourceService->replaceHeldSources($sale, $lines, $data->sources, $transitionId, $organizationId);
            } else {
                $this->saleSourceService->replaceSources($sale, $lines, $data->sources, $organizationId);
                $this->saleSourceService->assertSourcesCoverSale($sale, $organizationId);
            }

            $this->move($sale, SaleEvent::ChangeSources, $this->context($sale, false), transitionId: $transitionId);
        });
    }

    /**
     * Goods of the sale came back: it goes on in the mode that can owe them, for good, at the same
     * status. Nobody asks for it, so it is not a gesture of the state machine. Assumes the caller's
     * transaction and its lock on the sale.
     */
    public function changeModeOnReturn(Sale $sale): void
    {
        if ($sale->mode === $sale->mode->onceReturned()) {
            return;
        }

        $sale->mode = $sale->mode->onceReturned();
        $sale->save();
        $this->recordTransition($sale, SaleEvent::ChangeMode, $sale->status);
    }

    /**
     * Moves an active or completed sale to `cancelling`; only the system makes it `cancelled`. Refused once
     * its goods moved in the stock, even when a return brought them all back.
     *
     * @throws SaleException If the sale is neither active nor completed, or its goods moved in the stock.
     */
    public function cancel(Sale $sale, ?string $reason): Sale
    {
        return $this->withLockedSale($sale, function (Sale $sale, string $organizationId) use ($reason): void {
            $this->assertGestureAllowed($sale, SaleEvent::Cancel);
            if ($this->fulfillmentService->hasMovedStock($sale, $organizationId)) {
                throw SaleException::stockMoved($sale->number);
            }

            $this->move($sale, SaleEvent::Cancel, $this->context($sale, false), $reason);
        });
    }

    /**
     * Takes a sale being cancelled back to `active`; what was already undone stays undone.
     *
     * @throws SaleException If the sale is not being cancelled.
     */
    public function resume(Sale $sale, ?string $reason): Sale
    {
        return $this->withLockedSale($sale, function (Sale $sale) use ($reason): void {
            $this->move($sale, SaleEvent::Resume, $this->context($sale, false), $reason);
        });
    }

    /**
     * Calculates the sale again with today's customer, catalog and taxes, at the prices it holds.
     * A catalog price that moved is refused; once the sale is approved, the cashier may keep the
     * approved prices instead. A refusal of an approved sale says it is locked.
     *
     * @throws SaleException If a line is no longer sellable, a price moved and is not kept, or the amounts changed.
     * @throws TaxException If the taxes of a line cannot be calculated.
     */
    private function assertStillSellable(Sale $sale, string $organizationId, bool $keepApprovedPrices = false): void
    {
        $isApproved = $sale->status === SaleStatus::Approved;

        /** @var Collection<int, SaleLine> $storedLines */
        $storedLines = SaleLine::query()
            ->where('organization_id', $organizationId)
            ->where('sale_id', $sale->id)
            ->orderBy('position')
            ->get();
        try {
            $current = $this->saleCalculationService->recalculate($sale, $storedLines, $organizationId);
        } catch (SaleException $obstacle) {
            throw $isApproved ? SaleException::confirmationBlocked($sale->number, $obstacle) : $obstacle;
        }

        if ($current['price_changes'] !== [] && !$isApproved) {
            throw SaleException::pricesChangedSinceDraft($sale->number, $current['price_changes']);
        }
        if ($current['price_changes'] !== [] && !$keepApprovedPrices) {
            throw SaleException::pricesChangedSinceApproval($sale->number, $current['price_changes']);
        }

        $this->saleAssertion->assertAmountsUnchanged($sale, $storedLines, $current['lines']);
    }

    /**
     * @throws SaleException If the sources no longer fit the items, a warehouse is unavailable or the stock is short.
     */
    private function moveStockAtConfirmation(Sale $sale, string $transitionId, string $organizationId): void
    {
        $this->saleSourceService->keepStockTracking($sale, $organizationId);

        $flow = $sale->mode->flow();
        $type = $flow->confirmationTransactionType();

        if ($flow->deliversAtConfirmation()) {
            $this->fulfillmentService->deliverSale($sale, $organizationId);
        } elseif ($type !== null) {
            $this->saleSourceService->recordConfirmation($sale, $type, $transitionId, $organizationId);
        }
    }

    /**
     * @param  Closure(Sale, string): mixed  $apply
     */
    private function withLockedSale(Sale $sale, Closure $apply): Sale
    {
        $organizationId = currentOrganizationId();

        return DB::transaction(function () use ($sale, $apply, $organizationId): Sale {
            /** @var Sale $lockedSale */
            $lockedSale = Sale::query()
                ->where('organization_id', $organizationId)
                ->whereKey($sale->id)
                ->lockForUpdate()
                ->firstOrFail();
            $apply($lockedSale, $organizationId);

            return $lockedSale;
        });
    }

    private function backToDraft(Sale $sale, SaleEvent $event): void
    {
        $sale->approval_reasons = null;

        $this->move($sale, $event, $this->context($sale, false));
    }

    /**
     * Everything paid at once needs no approval; a lower share is a credit and needs a due date.
     *
     * @throws SaleException If the credit goes to the walk-in customer, or no due date applies from today on.
     */
    private function settleApproval(Sale $sale, string $organizationId, Customer $customer): void
    {
        $sale->approval_reasons = null;

        if ($sale->required_payment_percent >= Sale::FULL_PAYMENT_PERCENT) {
            return;
        }

        $this->saleAssertion->assertCreditAllowed($customer, $sale->required_payment_percent);
        $this->assertDueDateCurrent($sale, $organizationId, $customer, customerDatePassedCountsAsNone: true);

        $sale->approval_reasons = [SaleApprovalReason::CreditGranted->value];
    }

    /**
     * The due date is the one on the sale, else the customer's. When settling a draft, a past customer date counts as none.
     *
     * @throws SaleException If the date typed has passed, or none applies.
     */
    private function assertDueDateCurrent(Sale $sale, string $organizationId, ?Customer $customer = null, bool $customerDatePassedCountsAsNone = false): void
    {
        if ($sale->required_payment_percent >= Sale::FULL_PAYMENT_PERCENT) {
            return;
        }

        $today = $this->organizationInterface->today($organizationId)->toDateString();
        $typed = $sale->payment_due_date?->toDateString();

        if ($typed !== null && $typed < $today) {
            throw SaleException::paymentDueDatePassed($sale->number, $typed);
        }

        $customer ??= $this->customer($sale, $organizationId);
        $dueDate = $sale->dueDate($customer->payment_due_date)?->toDateString();

        if ($dueDate === null) {
            throw SaleException::paymentDueDateMissing($sale->number, $sale->required_payment_percent);
        }

        if ($dueDate < $today) {
            throw $customerDatePassedCountsAsNone
                ? SaleException::paymentDueDateMissing($sale->number, $sale->required_payment_percent)
                : SaleException::paymentDueDatePassed($sale->number, $dueDate);
        }
    }

    private function customer(Sale $sale, string $organizationId): Customer
    {
        /** @var Customer */
        return Customer::query()
            ->withTrashed()
            ->where('organization_id', $organizationId)
            ->whereKey($sale->customer_id)
            ->firstOrFail(['id', 'name', 'is_active', 'is_walk_in', 'payment_due_date', 'deleted_at']);
    }

    /**
     * An inactive or deleted customer takes no new commitment; what is confirmed goes on.
     *
     * @throws SaleException
     */
    private function buyingCustomer(Sale $sale, string $organizationId): Customer
    {
        $customer = $this->customer($sale, $organizationId);

        if ($customer->trashed()) {
            throw SaleException::customerUnavailable($customer->id);
        }

        $this->saleAssertion->assertCustomerCanBuy($customer);

        return $customer;
    }

    private function context(Sale $sale, bool $actorMayApprove): SaleTransitionContext
    {
        return new SaleTransitionContext(
            needsApproval: $sale->approval_reasons !== null && $sale->approval_reasons !== [],
            actorMayApprove: $actorMayApprove,
        );
    }

    /**
     * Refuses a gesture the status never allows, using the most lenient guard context.
     *
     * @throws SaleException
     */
    private function assertGestureAllowed(Sale $sale, SaleEvent $event): void
    {
        $this->saleStateMachine
            ->actor($sale->status, new SaleTransitionContext(needsApproval: false, actorMayApprove: true))
            ->trigger($event, $this->refusal($sale));
    }

    /**
     * Saves the sale at its new status and records the transition, under the id given when an
     * inventory transaction of the gesture already names it.
     *
     * @throws SaleException If the status does not allow the event.
     */
    private function move(Sale $sale, SaleEvent $event, SaleTransitionContext $context, ?string $reason = null, ?string $transitionId = null): void
    {
        $result = $this->saleStateMachine
            ->actor($sale->status, $context)
            ->trigger($event, $this->refusal($sale));

        $from = $sale->status;
        $sale->status = SaleStatus::from(StateMachineValue::normalize($result->to));
        $sale->save();
        $this->recordTransition($sale, $event, $from, $reason, $transitionId);
    }

    /** Writes the trace of a gesture, the sale being at its status after it. */
    private function recordTransition(Sale $sale, SaleEvent $event, SaleStatus $from, ?string $reason = null, ?string $transitionId = null): void
    {
        SaleTransition::query()->forceCreate([
            'id'              => $transitionId ?? (string) Str::uuid7(),
            'organization_id' => $sale->organization_id,
            'sale_id'         => $sale->id,
            'event'           => $event,
            'from_status'     => $from,
            'to_status'       => $sale->status,
            'created_by'      => $this->currentMemberRoleId(),
            'reason'          => $reason,
        ]);
    }

    /** @return Closure(TransitionFailure): SaleException */
    private function refusal(Sale $sale): Closure
    {
        return fn (TransitionFailure $failure): SaleException => SaleException::gestureNotAllowed(
            $sale->number,
            StateMachineValue::normalize($failure->state),
            StateMachineValue::normalize($failure->event),
            array_map(StateMachineValue::normalize(...), $failure->allowedEvents),
        );
    }

    private function currentMemberRoleId(): ?string
    {
        $memberRoleId = authContext()->memberRole()?->getKey();

        return $memberRoleId === null ? null : (string) $memberRoleId;
    }
}
