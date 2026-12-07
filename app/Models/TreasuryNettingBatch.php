<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property CarbonImmutable $netting_date
 * @property string $amount
 * @property string $status
 */
class TreasuryNettingBatch extends Model
{
    protected $fillable = [
        'store_id',
        'branch_id',
        'fiscal_year_id',
        'accounting_period_id',
        'party_id',
        'netting_date',
        'amount',
        'idempotency_key',
        'request_hash',
        'journal_entry_id',
        'status',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'netting_date' => 'immutable_date',
            'amount' => 'decimal:2',
        ];
    }

    /** @return HasMany<TreasuryNettingLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(TreasuryNettingLine::class, 'batch_id');
    }

    /** @return BelongsTo<Party, $this> */
    public function party(): BelongsTo
    {
        return $this->belongsTo(Party::class);
    }

    /** @return BelongsTo<JournalEntry, $this> */
    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }
}
