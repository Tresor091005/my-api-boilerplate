<?php

declare(strict_types=1);

namespace Lahatre\Catalog\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Lahatre\Catalog\Database\Factories\StockAdjustmentFactory;
use Lahatre\Catalog\Enums\StockAdjustmentMode;
use Lahatre\Shared\Traits\SharedTraits;

/**
 * @property string $id
 * @property string $organization_id
 * @property StockAdjustmentMode $mode
 * @property string $reason
 * @property string|null $inventory_transaction_id none when no line changed anything
 * @property string|null $created_by the member role that made the gesture
 * @property CarbonImmutable|null $created_at
 * @property-read Collection<int, StockAdjustmentLine> $lines
 *
 * @method static StockAdjustmentFactory factory($count = null, $state = [])
 * @method static Builder<static>|StockAdjustment newModelQuery()
 * @method static Builder<static>|StockAdjustment newQuery()
 * @method static Builder<static>|StockAdjustment query()
 * @method static Builder<static>|StockAdjustment whereCreatedAt($value)
 * @method static Builder<static>|StockAdjustment whereCreatedBy($value)
 * @method static Builder<static>|StockAdjustment whereId($value)
 * @method static Builder<static>|StockAdjustment whereInventoryTransactionId($value)
 * @method static Builder<static>|StockAdjustment whereMode($value)
 * @method static Builder<static>|StockAdjustment whereOrganizationId($value)
 * @method static Builder<static>|StockAdjustment whereReason($value)
 *
 * @mixin \Eloquent
 */
class StockAdjustment extends Model
{
    /** @use HasFactory<StockAdjustmentFactory> */
    use HasFactory;

    use SharedTraits;

    public const UPDATED_AT = null;

    protected $table = 'catalog_stock_adjustments';

    protected $fillable = [
        'organization_id',
        'mode',
        'reason',
        'inventory_transaction_id',
        'created_by',
    ];

    protected $casts = [
        'id'                       => 'string',
        'organization_id'          => 'string',
        'mode'                     => StockAdjustmentMode::class,
        'reason'                   => 'string',
        'inventory_transaction_id' => 'string',
        'created_by'               => 'string',
        'created_at'               => 'immutable_datetime',
    ];

    public function lines(): HasMany
    {
        return $this->hasMany(StockAdjustmentLine::class)
            ->where('catalog_stock_adjustment_lines.organization_id', currentOrganizationId())
            ->orderBy('position');
    }
}
