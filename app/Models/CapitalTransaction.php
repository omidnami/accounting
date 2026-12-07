<?php

namespace App\Models;

use App\Enums\CapitalSettlementType;
use App\Enums\CapitalTransactionKind;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property CarbonImmutable $transaction_date
 * @property CapitalTransactionKind $kind
 * @property CapitalSettlementType $settlement_type
 * @property string $amount
 * @property string $status
 */
class CapitalTransaction extends Model
{
    private bool $reversalAuthorized = false;

    protected $fillable = [
        'store_id',
        'branch_id',
        'fiscal_year_id',
        'accounting_period_id',
        'document_number',
        'transaction_date',
        'kind',
        'settlement_type',
        'treasury_account_id',
        'asset_account_id',
        'party_id',
        'amount',
        'reference',
        'description',
        'status',
        'idempotency_key',
        'request_hash',
        'journal_entry_id',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'transaction_date' => 'immutable_date',
            'kind' => CapitalTransactionKind::class,
            'settlement_type' => CapitalSettlementType::class,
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
    public function treasuryAccount(): BelongsTo
    {
        return $this->belongsTo(TreasuryAccount::class);
    }

    /** @return BelongsTo<Account, $this> */
    public function assetAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'asset_account_id');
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
        static::updating(function (CapitalTransaction $transaction): void {
            $dirty = array_keys($transaction->getDirty());
            $onlyJournalEntry = array_diff($dirty, ['journal_entry_id', 'updated_at']) === [];

            if ($transaction->isDirty('journal_entry_id') && $onlyJournalEntry) {
                return;
            }

            if ($transaction->reversalAuthorized
                && $transaction->isDirty('status')
                && $transaction->status === 'reversed'
                && array_diff($dirty, ['status', 'updated_at']) === []) {
                return;
            }

            throw new DomainException('سند آورده یا برداشت سرمایه قابل ویرایش نیست.');
        });

        static::deleting(function (): void {
            throw new DomainException('سند آورده یا برداشت سرمایه قابل حذف نیست.');
        });
    }
}
