<?php

declare(strict_types=1);

namespace Lahatre\Catalog\Contracts;

use Illuminate\Support\Collection;
use Lahatre\Catalog\Data\SellableItemQueryData;
use Lahatre\Catalog\ViewData\SellableItemViewData;

interface CatalogInterface
{
    /**
     * What a sale needs per (item, unit, price level); a missing item is absent,
     * a missing level leaves level and price empty, and the caller decides what to refuse.
     *
     * @param  Collection<int, SellableItemQueryData>  $requests
     * @return Collection<string, SellableItemViewData> keyed by "{catalog_item_id}:{unit_code}:{price_level_id}"
     */
    public function sellableItems(string $organizationId, Collection $requests): Collection;

    /**
     * The inventory item of each catalog item whose stock is tracked; an item
     * without one, or whose tracking is off, is absent. An inactive item stays:
     * being sellable is checked apart, and goods already sold still leave the
     * stock.
     *
     * @param  Collection<int, string>  $catalogItemIds
     * @return Collection<string, string> inventory item ids keyed by catalog item id
     */
    public function trackedInventoryItems(string $organizationId, Collection $catalogItemIds): Collection;

    /**
     * The inventory location of each warehouse, active or not; a deleted or
     * unknown warehouse is absent. Inventory refuses an inactive one itself.
     *
     * @param  Collection<int, string>  $stockLocationIds
     * @return Collection<string, string> inventory location ids keyed by stock location id
     */
    public function inventoryLocations(string $organizationId, Collection $stockLocationIds): Collection;

    /**
     * The inventory location of each warehouse that can move stock now; a
     * deleted, unknown or inactive warehouse is absent.
     *
     * @param  Collection<int, string>  $stockLocationIds
     * @return Collection<string, string> inventory location ids keyed by stock location id
     */
    public function activeInventoryLocations(string $organizationId, Collection $stockLocationIds): Collection;
}
