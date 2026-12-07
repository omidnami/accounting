<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property CarbonImmutable $transfer_date
 * @property string $amount
 * @property string $status
 */
class TreasuryTransfer extends Model
{
    private bool $reversalAuthorized = false;

    protected $fillable = [
        'store_id',
        'branch_id',
        'fiscal_year_id',
        'accounting_period_id',
        'transfer_number',
        'transfer_date',
        'source_treasury_account_id',
        'destination_treasury_account_id',
        'amount',
        'reference',
        'description',
        'idempotency_key',
        'request_hash',
        'journal_entry_id',
        'status',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'transfer_date' => 'immutable_date',
            'amount' => 'decimal:2',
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

    /** @return BelongsTo<TreasuryAccount, $this> */
    public function sourceTreasuryAccount(): BelongsTo
    {
        return $this->belongsTo(TreasuryAccount::class, 'source_treasury_account_id');
    }

    /** @return BelongsTo<TreasuryAccount, $this> */
    public function destinationTreasuryAccount(): BelongsTo
    {
        return $this->belongsTo(TreasuryAccount::class, 'destination_treasury_account_id');
    }

    /** @return BelongsTo<JournalEntry, $this> */
    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function markReversed(): self
    {
        $this->reversalAuthorized = true;

        try {
            $this->status = 'reversed';
            $this->save();
        } finally {
            $this->reversalAuthorized = false;
        }

        return $this;
    }

    protected static function booted(): void
    {
        static::updating(function (TreasuryTransfer $transfer): void {
            $dirty = array_keys($transfer->getDirty());
            $onlyJournalEntry = array_diff($dirty, ['journal_entry_id', 'updated_at']) === [];

            if ($transfer->isDirty('journal_entry_id') && $onlyJournalEntry) {
                return;
            }

            if ($transfer->reversalAuthorized
                && $transfer->isDirty('status')
                && $transfer->status === 'reversed'
                && array_diff($dirty, ['status', 'updated_at']) === []) {
                return;
            }

            throw new DomainException('سند انتقال وجه قابل ویرایش نیست.');
        });

        static::deleting(function (): void {
            throw new DomainException('سند انتقال وجه قابل حذف نیست.');
        });
    }
}
