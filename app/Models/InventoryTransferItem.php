<?php

namespace App\Models;

use App\Support\Decimal;
use DomainException;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InventoryTransferItem extends Model
{
    /** @use HasFactory<Factory<static>> */
    use HasFactory;

    private bool $completionAuthorized = false;

    protected $fillable = [
        'inventory_transfer_id',
        'product_id',
        'source_movement_id',
        'quantity',
        'unit_cost',
        'total_cost',
        'received_quantity',
        'received_total_cost',
        'discrepancy_quantity',
        'discrepancy_total_cost',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:3',
            'unit_cost' => 'decimal:4',
            'total_cost' => 'decimal:2',
            'received_quantity' => 'decimal:3',
            'received_total_cost' => 'decimal:2',
            'discrepancy_quantity' => 'decimal:3',
            'discrepancy_total_cost' => 'decimal:2',
        ];
    }

    /** @return BelongsTo<InventoryTransfer, $this> */
    public function transfer(): BelongsTo
    {
        return $this->belongsTo(InventoryTransfer::class, 'inventory_transfer_id');
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /** @return BelongsTo<InventoryMovement, $this> */
    public function sourceMovement(): BelongsTo
    {
        return $this->belongsTo(InventoryMovement::class, 'source_movement_id');
    }

    public function remainingQuantity(): string
    {
        return Decimal::subtract(
            Decimal::subtract($this->quantity, $this->received_quantity ?? '0.000', 3),
            ($this->discrepancy_quantity ?? '0.000'),
            3,
        );
    }

    public function remainingCost(): string
    {
        return Decimal::subtract(
            Decimal::subtract($this->total_cost, $this->received_total_cost ?? '0.00', 2),
            ($this->discrepancy_total_cost ?? '0.00'),
            2,
        );
    }

    public function linkSourceMovement(InventoryMovement $movement): self
    {
        $this->completionAuthorized = true;

        try {
            $this->forceFill(['source_movement_id' => $movement->id])->save();
        } finally {
            $this->completionAuthorized = false;
        }

        return $this;
    }

    public function recordReceived(string $quantity, string $totalCost): self
    {
        $this->completionAuthorized = true;

        try {
            $this->forceFill([
                'received_quantity' => Decimal::add($this->received_quantity ?? '0.000', $quantity, 3),
                'received_total_cost' => Decimal::add($this->received_total_cost ?? '0.00', $totalCost, 2),
            ])->save();
        } finally {
            $this->completionAuthorized = false;
        }

        return $this;
    }

    public function recordDiscrepancy(string $quantity, string $totalCost): self
    {
        $this->completionAuthorized = true;

        try {
            $this->forceFill([
                'discrepancy_quantity' => Decimal::add($this->discrepancy_quantity ?? '0.000', $quantity, 3),
                'discrepancy_total_cost' => Decimal::add($this->discrepancy_total_cost ?? '0.00', $totalCost, 2),
            ])->save();
        } finally {
            $this->completionAuthorized = false;
        }

        return $this;
    }

    public function recordCostSnapshot(string $unitCost, string $totalCost): self
    {
        $this->completionAuthorized = true;

        try {
            $this->forceFill([
                'unit_cost' => $unitCost,
                'total_cost' => $totalCost,
            ])->save();
        } finally {
            $this->completionAuthorized = false;
        }

        return $this;
    }

    protected static function booted(): void
    {
        static::updating(function (InventoryTransferItem $item): void {
            if (! $item->completionAuthorized) {
                throw new DomainException('اقلام سند انتقال انبار قابل ویرایش نیستند.');
            }
        });

        static::deleting(function (): void {
            throw new DomainException('اقلام سند انتقال انبار قابل حذف نیستند.');
        });
    }
}
