<?php

declare(strict_types=1);

namespace Lahatre\Catalog\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Lahatre\Catalog\Database\Factories\StockAdjustmentLineFactory;
use Lahatre\Catalog\Enums\CatalogItemType;
use Lahatre\Shared\Traits\SharedTraits;

/**
 * @property string $id
 * @property string $organization_id
 * @property string $stock_adjustment_id
 * @property string $stock_location_id
 * @property CatalogItemType $catalog_item_type
 * @property string $catalog_item_id
 * @property int $position
 * @property int $quantity_before on hand, in base units
 * @property int $quantity_after on hand, in base units
 * @property string $display_unit_code unit the quantities are shown in
 * @property int $cost of the goods that entered, negative when they left, in minor units
 * @property string $currency_code
 * @property-read CatalogItem|null $catalogItem
 * @property-read Model|null $item
 * @property-read StockLocation|null $stockLocation
 * @property-read StockAdjustment|null $adjustment
 *
 * @method static StockAdjustmentLineFactory factory($count = null, $state = [])
 * @method static Builder<static>|StockAdjustmentLine newModelQuery()
 * @method static Builder<static>|StockAdjustmentLine newQuery()
 * @method static Builder<static>|StockAdjustmentLine query()
 * @method static Builder<static>|StockAdjustmentLine whereCatalogItemId($value)
 * @method static Builder<static>|StockAdjustmentLine whereCatalogItemType($value)
 * @method static Builder<static>|StockAdjustmentLine whereCost($value)
 * @method static Builder<static>|StockAdjustmentLine whereCurrencyCode($value)
 * @method static Builder<static>|StockAdjustmentLine whereDisplayUnitCode($value)
 * @method static Builder<static>|StockAdjustmentLine whereId($value)
 * @method static Builder<static>|StockAdjustmentLine whereOrganizationId($value)
 * @method static Builder<static>|StockAdjustmentLine wherePosition($value)
 * @method static Builder<static>|StockAdjustmentLine whereQuantityAfter($value)
 * @method static Builder<static>|StockAdjustmentLine whereQuantityBefore($value)
 * @method static Builder<static>|StockAdjustmentLine whereStockAdjustmentId($value)
 * @method static Builder<static>|StockAdjustmentLine whereStockLocationId($value)
 *
 * @mixin \Eloquent
 */
class StockAdjustmentLine extends Model
{
    /** @use HasFactory<StockAdjustmentLineFactory> */
    use HasFactory;

    use SharedTraits;

    public $timestamps = false;

    protected $table = 'catalog_stock_adjustment_lines';

    protected $fillable = [
        'organization_id',
        'stock_adjustment_id',
        'stock_location_id',
        'catalog_item_type',
        'catalog_item_id',
        'position',
        'quantity_before',
        'quantity_after',
        'display_unit_code',
        'cost',
        'currency_code',
    ];

    protected $casts = [
        'id'                  => 'string',
        'organization_id'     => 'string',
        'stock_adjustment_id' => 'string',
        'stock_location_id'   => 'string',
        'catalog_item_type'   => CatalogItemType::class,
        'catalog_item_id'     => 'string',
        'position'            => 'integer',
        'quantity_before'     => 'integer',
        'quantity_after'      => 'integer',
        'display_unit_code'   => 'string',
        'cost'                => 'integer',
        'currency_code'       => 'string',
    ];

    public function adjustment(): BelongsTo
    {
        return $this->belongsTo(StockAdjustment::class, 'stock_adjustment_id')
            ->where('catalog_stock_adjustments.organization_id', currentOrganizationId());
    }

    public function stockLocation(): BelongsTo
    {
        return $this->belongsTo(StockLocation::class, 'stock_location_id')
            ->where('catalog_stock_locations.organization_id', currentOrganizationId());
    }

    public function catalogItem(): BelongsTo
    {
        return $this->belongsTo(CatalogItem::class, 'catalog_item_id', 'id')
            ->where('catalog_items.organization_id', currentOrganizationId());
    }

    public function item(): MorphTo
    {
        return $this->morphTo('item', 'catalog_item_type', 'catalog_item_id')
            ->where('organization_id', currentOrganizationId());
    }
}
