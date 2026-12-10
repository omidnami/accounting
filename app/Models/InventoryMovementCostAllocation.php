<?php

namespace App\Models;

use DomainException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $quantity
 * @property string $unit_cost
 * @property string $total_cost
 */
class InventoryMovementCostAllocation extends Model
{
    protected $fillable = [
        'inventory_movement_id',
        'inventory_cost_layer_id',
        'quantity',
        'unit_cost',
        'total_cost',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:3',
            'unit_cost' => 'decimal:4',
            'total_cost' => 'decimal:2',
        ];
    }

    /** @return BelongsTo<InventoryMovement, $this> */
    public function movement(): BelongsTo
    {
        return $this->belongsTo(InventoryMovement::class, 'inventory_movement_id');
    }

    /** @return BelongsTo<InventoryCostLayer, $this> */
    public function layer(): BelongsTo
    {
        return $this->belongsTo(InventoryCostLayer::class, 'inventory_cost_layer_id');
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new DomainException('تخصیص لایهٔ هزینه append-only است.'));
        static::deleting(fn () => throw new DomainException('تخصیص لایهٔ هزینه append-only است.'));
    }
}
