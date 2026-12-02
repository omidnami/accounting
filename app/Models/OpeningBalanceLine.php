<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OpeningBalanceLine extends Model
{
    protected $fillable = [
        'opening_batch_id',
        'line_type',
        'account_id',
        'party_id',
        'treasury_account_id',
        'warehouse_id',
        'product_id',
        'quantity',
        'unit_cost',
        'debit',
        'credit',
        'description',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:3',
            'unit_cost' => 'decimal:4',
            'debit' => 'decimal:2',
            'credit' => 'decimal:2',
        ];
    }

    /**
     * @return BelongsTo<OpeningBatch, $this>
     */
    public function batch(): BelongsTo
    {
        return $this->belongsTo(OpeningBatch::class, 'opening_batch_id');
    }

    /**
     * @return BelongsTo<Account, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }
}
