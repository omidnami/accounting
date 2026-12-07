<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TreasuryAllocationLine extends Model
{
    protected $fillable = [
        'batch_id',
        'source_type',
        'source_id',
        'invoice_id',
        'amount',
    ];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2'];
    }

    /** @return BelongsTo<TreasuryAllocationBatch, $this> */
    public function batch(): BelongsTo
    {
        return $this->belongsTo(TreasuryAllocationBatch::class, 'batch_id');
    }

    /** @return BelongsTo<Invoice, $this> */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }
}
