<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property CarbonImmutable $receipt_date
 */
class InventoryTransferReceipt extends Model
{
    protected $fillable = [
        'inventory_transfer_id',
        'receipt_date',
        'quantity',
        'total_cost',
        'journal_entry_id',
        'idempotency_key',
        'idempotency_request_hash',
        'received_by',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'receipt_date' => 'immutable_date',
            'quantity' => 'decimal:3',
            'total_cost' => 'decimal:2',
        ];
    }

    /** @return BelongsTo<InventoryTransfer, $this> */
    public function transfer(): BelongsTo
    {
        return $this->belongsTo(InventoryTransfer::class, 'inventory_transfer_id');
    }

    /** @return BelongsTo<JournalEntry, $this> */
    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }

    /** @return BelongsTo<User, $this> */
    public function receiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }

    /** @return HasMany<InventoryTransferReceiptItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(InventoryTransferReceiptItem::class);
    }
}
