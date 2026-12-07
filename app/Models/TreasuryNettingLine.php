<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TreasuryNettingLine extends Model
{
    protected $fillable = ['batch_id', 'side', 'invoice_id', 'amount'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2'];
    }

    /** @return BelongsTo<TreasuryNettingBatch, $this> */
    public function batch(): BelongsTo
    {
        return $this->belongsTo(TreasuryNettingBatch::class, 'batch_id');
    }

    /** @return BelongsTo<Invoice, $this> */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }
}
