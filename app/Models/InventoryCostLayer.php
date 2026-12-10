<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property string $quantity_received
 * @property string $quantity_remaining
 * @property string $unit_cost
 * @property string $value_received
 * @property string $value_remaining
 * @property string $status
 */
class InventoryCostLayer extends Model
{
    protected $fillable = [
        'store_id',
        'branch_id',
        'warehouse_id',
        'product_id',
        'product_batch_id',
        'source_movement_id',
        'source_layer_id',
        'received_at',
        'quantity_received',
        'quantity_remaining',
        'unit_cost',
        'value_received',
        'value_remaining',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'received_at' => 'immutable_date',
            'quantity_received' => 'decimal:3',
            'quantity_remaining' => 'decimal:3',
            'unit_cost' => 'decimal:4',
            'value_received' => 'decimal:2',
            'value_remaining' => 'decimal:2',
        ];
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /** @return BelongsTo<Warehouse, $this> */
    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    /** @return BelongsTo<ProductBatch, $this> */
    public function batch(): BelongsTo
    {
        return $this->belongsTo(ProductBatch::class, 'product_batch_id');
    }

    /** @return HasMany<InventoryMovementCostAllocation, $this> */
    public function movementAllocations(): HasMany
    {
        return $this->hasMany(InventoryMovementCostAllocation::class);
    }
}
