<?php

declare(strict_types=1);

namespace Lahatre\Inventory\Services\Stock;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Lahatre\Inventory\Data\InventoryStockExpirationData;
use Lahatre\Inventory\Exceptions\OrganizationScopeException;
use Lahatre\Inventory\Models\InventoryItem;
use Lahatre\Inventory\Models\InventoryStock;
use Lahatre\Inventory\Validation\LotExpirationRules;

class ManageInventoryStockService
{
    public function updateMetadata(InventoryStock $stock, ?array $metadata): InventoryStock
    {
        return DB::transaction(function () use ($stock, $metadata): InventoryStock {
            $ownedStock = $this->lockOwnedStock($stock);
            $ownedStock->metadata = $metadata;
            $ownedStock->save();

            return $ownedStock->refresh();
        });
    }

    /**
     * Completes or corrects the expiration of a lot, and keeps who changed it last and when. The
     * movements already recorded keep the date they were made with.
     *
     * @throws OrganizationScopeException
     * @throws ValidationException When the item does not expire, or the date is neither given nor marked as unknown
     */
    public function updateExpiration(InventoryStock $stock, InventoryStockExpirationData $data): InventoryStock
    {
        return DB::transaction(function () use ($stock, $data): InventoryStock {
            $ownedStock = $this->lockOwnedStock($stock);
            /** @var InventoryItem $item */
            $item = $ownedStock->item()->withTrashed()->firstOrFail();
            $errors = LotExpirationRules::errors($item, $data->expirationDate !== null, $data->expirationUnknown);

            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }

            if ($ownedStock->expiration_date?->toDateString() === $data->expirationDate?->toDateString()) {
                return $ownedStock;
            }

            $ownedStock->fill([
                'expiration_date'       => $data->expirationDate,
                'expiration_changed_at' => now(),
                'expiration_changed_by' => authContext()->memberRole()?->getKey(),
            ])->save();

            return $ownedStock->refresh();
        });
    }

    /**
     * @throws OrganizationScopeException
     */
    private function lockOwnedStock(InventoryStock $stock): InventoryStock
    {
        return InventoryStock::query()
            ->where('organization_id', currentOrganizationId())
            ->whereKey($stock->getKey())
            ->lockForUpdate()
            ->first() ?? throw OrganizationScopeException::mismatch();
    }
}
