<?php

namespace App\Models;

use DomainException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InvoiceVoid extends Model
{
    private bool $reversalLinkAuthorized = false;

    protected $fillable = [
        'store_id',
        'branch_id',
        'invoice_id',
        'reason',
        'status',
        'original_journal_entry_id',
        'reversal_journal_entry_id',
        'idempotency_key',
        'request_hash',
        'created_by',
        'voided_at',
    ];

    protected function casts(): array
    {
        return [
            'voided_at' => 'datetime',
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

    /** @return BelongsTo<Invoice, $this> */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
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

    public function linkReversal(JournalEntry $entry): self
    {
        $this->reversalLinkAuthorized = true;

        try {
            $this->forceFill(['reversal_journal_entry_id' => $entry->id])->save();
        } finally {
            $this->reversalLinkAuthorized = false;
        }

        return $this;
    }

    protected static function booted(): void
    {
        static::updating(function (InvoiceVoid $void): void {
            $dirty = array_keys($void->getDirty());
            $allowed = array_diff($dirty, [
                'reversal_journal_entry_id',
                'updated_at',
            ]) === [];

            if ($void->reversalLinkAuthorized
                && $void->isDirty('reversal_journal_entry_id')
                && $allowed) {
                return;
            }

            throw new DomainException('سند ابطال فاکتور قابل ویرایش نیست.');
        });

        static::deleting(function (): void {
            throw new DomainException('سند ابطال فاکتور قابل حذف نیست.');
        });
    }
}
