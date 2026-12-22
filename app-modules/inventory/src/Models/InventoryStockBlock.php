<?php

declare(strict_types=1);

namespace Lahatre\Inventory\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Lahatre\Inventory\Database\Factories\InventoryStockBlockFactory;
use Lahatre\Shared\Traits\SharedTraits;

/**
 * The part of a lot a reference (a sale, an order) has set aside: it left the lot's `remaining`
 * for its `blocked`, and only a transaction of that same reference releases it or takes it out.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $stock_id
 * @property string $reference_type
 * @property string $reference_id
 * @property int $quantity
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read InventoryStock $stock
 *
 * @method static InventoryStockBlockFactory factory($count = null, $state = [])
 * @method static Builder<static>|InventoryStockBlock newModelQuery()
 * @method static Builder<static>|InventoryStockBlock newQuery()
 * @method static Builder<static>|InventoryStockBlock query()
 * @method static Builder<static>|InventoryStockBlock whereCreatedAt($value)
 * @method static Builder<static>|InventoryStockBlock whereId($value)
 * @method static Builder<static>|InventoryStockBlock whereOrganizationId($value)
 * @method static Builder<static>|InventoryStockBlock whereQuantity($value)
 * @method static Builder<static>|InventoryStockBlock whereReferenceId($value)
 * @method static Builder<static>|InventoryStockBlock whereReferenceType($value)
 * @method static Builder<static>|InventoryStockBlock whereStockId($value)
 * @method static Builder<static>|InventoryStockBlock whereUpdatedAt($value)
 *
 * @mixin \Eloquent
 */
class InventoryStockBlock extends Model
{
    use SharedTraits;

    protected $table = 'inventory_stock_blocks';

    protected $fillable = [
        'organization_id',
        'stock_id',
        'reference_type',
        'reference_id',
        'quantity',
    ];

    protected $casts = [
        'id'              => 'string',
        'organization_id' => 'string',
        'stock_id'        => 'string',
        'reference_type'  => 'string',
        'reference_id'    => 'string',
        'quantity'        => 'integer',
        'created_at'      => 'immutable_datetime',
        'updated_at'      => 'immutable_datetime',
    ];

    /**
     * @return BelongsTo<InventoryStock, $this>
     */
    public function stock(): BelongsTo
    {
        return $this->belongsTo(InventoryStock::class, 'stock_id', 'id')
            ->where('organization_id', currentOrganizationId());
    }
}
