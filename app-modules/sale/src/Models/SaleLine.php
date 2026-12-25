<?php

declare(strict_types=1);

namespace Lahatre\Sale\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Lahatre\Catalog\Enums\CatalogItemType;
use Lahatre\Catalog\Models\PriceLevel;
use Lahatre\Sale\Database\Factories\SaleLineFactory;
use Lahatre\Shared\Traits\SharedTraits;

/**
 * Amounts are minor units of the sale's currency.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $sale_id
 * @property int $position
 * @property string $catalog_item_id
 * @property int $quantity in the ratio-1 base unit; `display_unit_code` is the unit sold in
 * @property int $delivered_quantity what completed fulfillments handed over, in the base unit
 * @property CatalogItemType $item_type
 * @property string $item_name
 * @property string $item_sku
 * @property string $display_unit_code
 * @property string $unit_name
 * @property string $price_level_id
 * @property string $price_level_name
 * @property int $unit_amount
 * @property string|null $tax_profile_id
 * @property int $amount
 * @property int $base_amount
 * @property int $included_tax_amount
 * @property int $added_tax_amount
 * @property int $total_amount
 * @property array<string, mixed> $tax_result
 * @property bool|null $is_stock_tracked whether the item tracked its stock when the sale was confirmed; null before
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Collection<int, SaleLineSource> $sources
 * @property-read Collection<int, SaleLinePreferredSource> $preferredSources
 *
 * @method static Builder<static>|SaleLine newModelQuery()
 * @method static Builder<static>|SaleLine newQuery()
 * @method static Builder<static>|SaleLine query()
 * @method static SaleLineFactory factory($count = null, $state = [])
 * @method static Builder<static>|SaleLine whereAddedTaxAmount($value)
 * @method static Builder<static>|SaleLine whereAmount($value)
 * @method static Builder<static>|SaleLine whereBaseAmount($value)
 * @method static Builder<static>|SaleLine whereCatalogItemId($value)
 * @method static Builder<static>|SaleLine whereCreatedAt($value)
 * @method static Builder<static>|SaleLine whereDeliveredQuantity($value)
 * @method static Builder<static>|SaleLine whereDisplayUnitCode($value)
 * @method static Builder<static>|SaleLine whereId($value)
 * @method static Builder<static>|SaleLine whereIncludedTaxAmount($value)
 * @method static Builder<static>|SaleLine whereIsStockTracked($value)
 * @method static Builder<static>|SaleLine whereItemName($value)
 * @method static Builder<static>|SaleLine whereItemSku($value)
 * @method static Builder<static>|SaleLine whereItemType($value)
 * @method static Builder<static>|SaleLine whereOrganizationId($value)
 * @method static Builder<static>|SaleLine wherePosition($value)
 * @method static Builder<static>|SaleLine wherePriceLevelId($value)
 * @method static Builder<static>|SaleLine wherePriceLevelName($value)
 * @method static Builder<static>|SaleLine whereQuantity($value)
 * @method static Builder<static>|SaleLine whereSaleId($value)
 * @method static Builder<static>|SaleLine whereTaxProfileId($value)
 * @method static Builder<static>|SaleLine whereTaxResult($value)
 * @method static Builder<static>|SaleLine whereTotalAmount($value)
 * @method static Builder<static>|SaleLine whereUnitAmount($value)
 * @method static Builder<static>|SaleLine whereUnitName($value)
 * @method static Builder<static>|SaleLine whereUpdatedAt($value)
 *
 * @mixin \Eloquent
 */
class SaleLine extends Model
{
    use SharedTraits;

    protected $table = 'sale_lines';

    protected $fillable = [
        'organization_id',
        'sale_id',
        'position',
        'catalog_item_id',
        'quantity',
        'delivered_quantity',
        'item_type',
        'item_name',
        'item_sku',
        'display_unit_code',
        'unit_name',
        'price_level_id',
        'price_level_name',
        'unit_amount',
        'tax_profile_id',
        'amount',
        'base_amount',
        'included_tax_amount',
        'added_tax_amount',
        'total_amount',
        'tax_result',
        'is_stock_tracked',
    ];

    protected $casts = [
        'id'                  => 'string',
        'organization_id'     => 'string',
        'sale_id'             => 'string',
        'position'            => 'integer',
        'catalog_item_id'     => 'string',
        'quantity'            => 'integer',
        'delivered_quantity'  => 'integer',
        'item_type'           => CatalogItemType::class,
        'item_name'           => 'string',
        'item_sku'            => 'string',
        'display_unit_code'   => 'string',
        'unit_name'           => 'string',
        'price_level_id'      => 'string',
        'price_level_name'    => 'string',
        'unit_amount'         => 'integer',
        'tax_profile_id'      => 'string',
        'amount'              => 'integer',
        'base_amount'         => 'integer',
        'included_tax_amount' => 'integer',
        'added_tax_amount'    => 'integer',
        'total_amount'        => 'integer',
        'tax_result'          => 'array',
        'is_stock_tracked'    => 'boolean',
        'created_at'          => 'immutable_datetime',
        'updated_at'          => 'immutable_datetime',
    ];

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class)
            ->where('sale_sales.organization_id', currentOrganizationId());
    }

    /** The price level the line was sold at, even deleted since. */
    public function priceLevel(): BelongsTo
    {
        return $this->belongsTo(PriceLevel::class)
            ->withTrashed()
            ->where('catalog_price_levels.organization_id', currentOrganizationId());
    }

    /** @return HasMany<SaleLineSource, $this> */
    public function sources(): HasMany
    {
        return $this->hasMany(SaleLineSource::class)
            ->where('sale_line_sources.organization_id', currentOrganizationId())
            ->orderBy('created_at')
            ->orderBy('id');
    }

    /** @return HasMany<SaleLinePreferredSource, $this> */
    public function preferredSources(): HasMany
    {
        return $this->hasMany(SaleLinePreferredSource::class)
            ->where('sale_line_preferred_sources.organization_id', currentOrganizationId())
            ->orderBy('created_at')
            ->orderBy('id');
    }
}
