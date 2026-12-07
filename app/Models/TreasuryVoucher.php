<?php

namespace App\Models;

use App\Enums\TreasurySettlementType;
use App\Enums\TreasuryVoucherKind;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property CarbonImmutable $voucher_date
 * @property TreasuryVoucherKind $kind
 * @property TreasurySettlementType $settlement_type
 * @property string $subtotal
 * @property string $tax_total
 * @property string $total
 * @property string $status
 */
class TreasuryVoucher extends Model
{
    private bool $reversalAuthorized = false;

    protected $fillable = [
        'store_id',
        'branch_id',
        'fiscal_year_id',
        'accounting_period_id',
        'document_number',
        'voucher_date',
        'kind',
        'settlement_type',
        'treasury_account_id',
        'party_id',
        'reference',
        'description',
        'subtotal',
        'tax_total',
        'total',
        'status',
        'idempotency_key',
        'request_hash',
        'journal_entry_id',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'voucher_date' => 'immutable_date',
            'kind' => TreasuryVoucherKind::class,
            'settlement_type' => TreasurySettlementType::class,
            'subtotal' => 'decimal:2',
            'tax_total' => 'decimal:2',
            'total' => 'decimal:2',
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

    /** @return HasMany<TreasuryVoucherLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(TreasuryVoucherLine::class, 'voucher_id')->orderBy('sort_order');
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
        static::updating(function (TreasuryVoucher $voucher): void {
            $dirty = array_keys($voucher->getDirty());
            $onlyJournalEntry = array_diff($dirty, ['journal_entry_id', 'updated_at']) === [];

            if ($voucher->isDirty('journal_entry_id') && $onlyJournalEntry) {
                return;
            }

            if ($voucher->reversalAuthorized
                && $voucher->isDirty('status')
                && $voucher->status === 'reversed'
                && array_diff($dirty, ['status', 'updated_at']) === []) {
                return;
            }

            throw new DomainException('سند هزینه یا سایر درآمد قابل ویرایش نیست.');
        });

        static::deleting(function (): void {
            throw new DomainException('سند هزینه یا سایر درآمد قابل حذف نیست.');
        });
    }
}
