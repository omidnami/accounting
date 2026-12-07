<?php

namespace App\Models;

use App\Enums\TreasuryReversalType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property TreasuryReversalType $document_type
 */
class TreasuryReversal extends Model
{
    protected $fillable = [
        'store_id',
        'branch_id',
        'document_type',
        'document_id',
        'original_journal_entry_id',
        'reversal_journal_entry_id',
        'reason',
        'status',
        'idempotency_key',
        'request_hash',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'document_type' => TreasuryReversalType::class,
        ];
    }

    /** @return BelongsTo<Store, $this> */
    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** @return BelongsTo<JournalEntry, $this> */
    public function originalJournalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'original_journal_entry_id');
    }

    /** @return BelongsTo<JournalEntry, $this> */
    public function reversalJournalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'reversal_journal_entry_id');
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
