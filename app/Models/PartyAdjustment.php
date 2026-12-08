<?php

namespace App\Models;

use App\Enums\PartyAdjustmentEffect;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property CarbonImmutable $adjustment_date
 * @property PartyAdjustmentEffect $effect
 * @property string $amount
 * @property string $status
 */
class PartyAdjustment extends Model
{
    private bool $reversalAuthorized = false;

    protected $fillable = [
        'store_id',
        'branch_id',
        'fiscal_year_id',
        'accounting_period_id',
        'document_number',
        'adjustment_date',
        'party_id',
        'effect',
        'gl_account_id',
        'amount',
        'reason',
        'status',
        'idempotency_key',
        'request_hash',
        'journal_entry_id',
        'reversal_entry_id',
        'reversed_at',
        'reversed_by',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'adjustment_date' => 'immutable_date',
            'effect' => PartyAdjustmentEffect::class,
            'amount' => 'decimal:2',
            'reversed_at' => 'datetime',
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

    /** @return BelongsTo<FiscalYear, $this> */
    public function fiscalYear(): BelongsTo
    {
        return $this->belongsTo(FiscalYear::class);
    }

    /** @return BelongsTo<AccountingPeriod, $this> */
    public function accountingPeriod(): BelongsTo
    {
        return $this->belongsTo(AccountingPeriod::class);
    }

    /** @return BelongsTo<Party, $this> */
    public function party(): BelongsTo
    {
        return $this->belongsTo(Party::class);
    }

    /** @return BelongsTo<Account, $this> */
    public function glAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'gl_account_id');
    }

    /** @return BelongsTo<JournalEntry, $this> */
    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }

    /** @return BelongsTo<JournalEntry, $this> */
    public function reversalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'reversal_entry_id');
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function markReversed(JournalEntry $reversal, User $actor): self
    {
        $this->reversalAuthorized = true;

        try {
            $this->forceFill([
                'status' => 'reversed',
                'reversal_entry_id' => $reversal->id,
                'reversed_at' => now(),
                'reversed_by' => $actor->id,
            ])->save();
        } finally {
            $this->reversalAuthorized = false;
        }

        return $this;
    }

    protected static function booted(): void
    {
        static::updating(function (PartyAdjustment $adjustment): void {
            $dirty = array_keys($adjustment->getDirty());
            $onlyJournalEntry = array_diff($dirty, ['journal_entry_id', 'updated_at']) === [];

            if ($adjustment->isDirty('journal_entry_id') && $onlyJournalEntry) {
                return;
            }

            if ($adjustment->reversalAuthorized
                && $adjustment->status === 'reversed'
                && array_diff($dirty, [
                    'status',
                    'reversal_entry_id',
                    'reversed_at',
                    'reversed_by',
                    'updated_at',
                ]) === []) {
                return;
            }

            throw new DomainException('سند تعدیل طرف‌حساب قابل ویرایش نیست.');
        });

        static::deleting(function (): void {
            throw new DomainException('سند تعدیل طرف‌حساب قابل حذف نیست.');
        });
    }
}
