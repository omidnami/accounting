<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class OpeningBatch extends Model
{
    protected $fillable = [
        'store_id',
        'branch_id',
        'fiscal_year_id',
        'opening_scope',
        'opening_date',
        'status',
        'journal_entry_id',
        'notes',
        'idempotency_key',
        'request_hash',
        'created_by',
        'posted_by',
        'posted_at',
        'reversal_entry_id',
        'reversed_at',
        'reversed_by',
    ];

    protected function casts(): array
    {
        return [
            'opening_date' => 'immutable_date',
            'posted_at' => 'datetime',
            'reversed_at' => 'datetime',
        ];
    }

    /**
     * @return HasMany<OpeningBalanceLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(OpeningBalanceLine::class);
    }

    /**
     * @return BelongsTo<JournalEntry, $this>
     */
    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }

    /**
     * @return BelongsTo<Branch, $this>
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * @return BelongsTo<FiscalYear, $this>
     */
    public function fiscalYear(): BelongsTo
    {
        return $this->belongsTo(FiscalYear::class);
    }
}
