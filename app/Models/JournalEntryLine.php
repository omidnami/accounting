<?php

namespace App\Models;

use App\Enums\JournalEntryKind;
use App\Enums\JournalEntryStatus;
use App\Support\Decimal;
use DomainException;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property numeric-string $debit
 * @property numeric-string $credit
 * @property array<string, mixed>|null $party_snapshot
 */
class JournalEntryLine extends Model
{
    /** @use HasFactory<Factory<static>> */
    use HasFactory;

    protected $fillable = [
        'journal_entry_id',
        'account_id',
        'party_id',
        'party_snapshot',
        'debit',
        'credit',
        'original_debit',
        'original_credit',
        'mapping_key_snapshot',
        'account_pack_version_snapshot',
        'description',
        'cashflow_category',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'party_snapshot' => 'array',
            'debit' => 'decimal:2',
            'credit' => 'decimal:2',
            'original_debit' => 'decimal:4',
            'original_credit' => 'decimal:4',
        ];
    }

    /**
     * @return HasMany<JournalEntryLineDimension, $this>
     */
    public function dimensions(): HasMany
    {
        return $this->hasMany(JournalEntryLineDimension::class);
    }

    /**
     * @return BelongsTo<JournalEntry, $this>
     */
    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }

    /**
     * @return BelongsTo<Account, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /**
     * @return BelongsTo<Party, $this>
     */
    public function party(): BelongsTo
    {
        return $this->belongsTo(Party::class);
    }

    protected static function booted(): void
    {
        static::saving(function (JournalEntryLine $line): void {
            $entry = $line->journalEntry()->first();

            if ($entry && $entry->status !== JournalEntryStatus::Draft) {
                throw new DomainException('ردیف سند ثبت‌شده قابل ویرایش نیست.');
            }

            $account = Account::query()->find($line->account_id);
            $historicalReversal = $entry?->isHistoricalReversal() ?? false;
            $historicalPartyAllowed = $entry?->allowsInactiveParty() ?? false;
            $closingEntry = $entry?->entry_kind === JournalEntryKind::Closing;

            if (! $account || (! $account->is_active && ! $historicalReversal && ! $closingEntry)) {
                throw new DomainException('ردیف سند باید به یک حساب فعال یا حساب سند معکوس تاریخی یا اختتامیه متصل باشد.');
            }

            if ($account->isGeneral()) {
                throw new DomainException('ثبت ردیف سند فقط روی حساب معین مجاز است.');
            }

            if ($account->requires_party && $line->party_id === null) {
                throw new DomainException('این حساب نیازمند تعیین طرف‌حساب است.');
            }

            if ($line->party_id !== null) {
                $party = Party::query()->find($line->party_id);

                if (! $party || (! $party->is_active && ! $historicalPartyAllowed)) {
                    throw new DomainException('طرف‌حساب ردیف سند باید معتبر باشد؛ طرف‌حساب غیرفعال فقط در سند معکوس تاریخی یا اصلاح تاریخی مجاز است.');
                }

                if ($entry && (int) $party->store_id !== (int) $entry->store_id) {
                    throw new DomainException('طرف‌حساب ردیف باید متعلق به فروشگاه سند باشد.');
                }
            }

            $debit = Decimal::normalize($line->debit, Decimal::MONEY_SCALE);
            $credit = Decimal::normalize($line->credit, Decimal::MONEY_SCALE);

            if (Decimal::compare($debit, '0', Decimal::MONEY_SCALE) < 0
                || Decimal::compare($credit, '0', Decimal::MONEY_SCALE) < 0) {
                throw new DomainException('مبلغ بدهکار یا بستانکار نمی‌تواند منفی باشد.');
            }

            if (Decimal::isPositive($debit) === Decimal::isPositive($credit)) {
                throw new DomainException('هر ردیف سند باید فقط یکی از مبالغ بدهکار یا بستانکار را داشته باشد.');
            }

            if ($entry && (int) $account->store_id !== (int) $entry->store_id) {
                throw new DomainException('حساب ردیف باید متعلق به فروشگاه سند باشد.');
            }
        });

        static::deleting(function (JournalEntryLine $line): void {
            if ($line->journalEntry()->where('status', JournalEntryStatus::Posted)->exists()) {
                throw new DomainException('ردیف سند ثبت‌شده قابل حذف نیست.');
            }
        });
    }
}
