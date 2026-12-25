<?php

declare(strict_types=1);

namespace Lahatre\Sale\Services\Fulfillment;

use Illuminate\Database\Eloquent\Model;
use Lahatre\Inventory\Enums\TransactionType;
use Lahatre\Sale\Models\Fulfillment;
use Lahatre\Sale\Models\Sale;

/**
 * What a sale mode decides about its goods leaving the stock; the services ask
 * it instead of testing the mode.
 */
interface FulfillmentFlow
{
    /** Whether the seller commits each line's sources on the draft, whole lines by validation. */
    public function sellerWritesSources(): bool;

    /** Whether a line takes preferred sources, a wish that binds nothing. */
    public function acceptsPreferredSources(): bool;

    /** The inventory transaction confirmation runs from the sources, previewed at validation; null when nothing moves. */
    public function confirmationTransactionType(): ?TransactionType;

    /** Whether confirmation hands everything over at once, as one completed fulfillment. */
    public function deliversAtConfirmation(): bool;

    /** Whether the sale keeps what it has not delivered blocked in the stock. */
    public function holdsGoods(): bool;

    /** Whether fulfillments are prepared one by one after confirmation. */
    public function takesFulfillments(): bool;

    /** Whether a fulfillment takes only from its line's sources, within what each has left. */
    public function fulfillmentsTakeFromSources(): bool;

    /** The reference a `ready` fulfillment blocks its goods under; null when the goods are already blocked. */
    public function blockReference(Sale $sale, Fulfillment $fulfillment): ?Model;

    /** The reference whose blocked goods a completed fulfillment takes out. */
    public function outReference(Sale $sale, Fulfillment $fulfillment): Model;

    /** Whether the sources of the sale may be replaced in its current status. */
    public function canChangeSources(Sale $sale): bool;
}
