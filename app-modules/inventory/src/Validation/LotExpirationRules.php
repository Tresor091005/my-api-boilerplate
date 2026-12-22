<?php

declare(strict_types=1);

namespace Lahatre\Inventory\Validation;

use Lahatre\Inventory\Models\InventoryItem;

final class LotExpirationRules
{
    /**
     * A lot of an item that expires needs its date, or the word that it is unknown, so that
     * forgetting it is never taken for not knowing it. A lot of any other item takes neither.
     *
     * @return array<string, string> The message of each refused field
     */
    public static function errors(InventoryItem $item, bool $hasDate, bool $isUnknown): array
    {
        if (!$item->is_expirable) {
            return array_filter([
                'expiration_date'    => $hasDate ? __('inventory::validation.expiration_date_prohibited_for_non_expirable_item') : null,
                'expiration_unknown' => $isUnknown ? __('inventory::validation.expiration_unknown_prohibited_for_non_expirable_item') : null,
            ]);
        }

        if ($hasDate && $isUnknown) {
            return ['expiration_unknown' => __('inventory::validation.expiration_date_and_unknown')];
        }

        return $hasDate || $isUnknown
            ? []
            : ['expiration_date' => __('inventory::validation.expiration_date_required_for_expirable_item')];
    }
}
