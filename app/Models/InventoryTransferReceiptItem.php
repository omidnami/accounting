<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InventoryTransferReceiptItem extends Model
{
    protected $fillable = [
        'inventory_transfer_receipt_id',
        'inventory_transfer_item_id',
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

    /** @return BelongsTo<InventoryTransferReceipt, $this> */
    public function receipt(): BelongsTo
    {
        return $this->belongsTo(InventoryTransferReceipt::class, 'inventory_transfer_receipt_id');
    }

    /** @return BelongsTo<InventoryTransferItem, $this> */
    public function transferItem(): BelongsTo
    {
        return $this->belongsTo(InventoryTransferItem::class, 'inventory_transfer_item_id');
    }
}
