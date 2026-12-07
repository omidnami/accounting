<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $store_id
 * @property int $branch_id
 * @property int $fiscal_year_id
 * @property string $opening_scope
 * @property CarbonImmutable $opening_date
 * @property string $status
 * @property int|null $journal_entry_id
 * @property CarbonImmutable|null $posted_at
 * @property CarbonImmutable|null $reversed_at
 */
class OpeningBatch extends Model
{
    protected $fillable = [
        'store_id',
        'branch_id',
        'fiscal_year_id',
        'opening_scope',
        'scope_key',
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
