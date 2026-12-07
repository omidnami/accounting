<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property CarbonImmutable $allocation_date
 * @property string $amount
 * @property string $direction
 * @property string $status
 */
class TreasuryAllocationBatch extends Model
{
    protected $fillable = [
        'store_id',
        'branch_id',
        'fiscal_year_id',
        'accounting_period_id',
        'direction',
        'party_id',
        'allocation_date',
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
            'allocation_date' => 'immutable_date',
            'amount' => 'decimal:2',
        ];
    }

    /** @return HasMany<TreasuryAllocationLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(TreasuryAllocationLine::class, 'batch_id');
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

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
