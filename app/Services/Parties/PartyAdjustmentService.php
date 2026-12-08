<?php

namespace App\Services\Parties;

use App\Enums\AccountLevel;
use App\Enums\DocumentType;
use App\Enums\JournalEntryStatus;
use App\Enums\PartyAdjustmentEffect;
use App\Models\Account;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Party;
use App\Models\PartyAdjustment;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Accounting\AccountingPeriodLockService;
use App\Services\Accounting\DocumentNumberService;
use App\Services\Accounting\PostingService;
use App\Services\Accounting\SettingService;
use App\Services\Audit\AuditLogService;
use App\Support\Decimal;
use App\Support\IdempotencyHasher;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class PartyAdjustmentService
{
    public function __construct(
        private readonly PostingService $posting,
        private readonly DocumentNumberService $documentNumbers,
        private readonly AccountingPeriodLockService $periods,
        private readonly SettingService $settings,
        private readonly AuditLogService $audit,
    ) {}

    public function post(
        Store $store,
        Branch $branch,
        string $adjustmentDate,
        int $partyId,
        string $effect,
        int $glAccountId,
        string|int|float $amount,
        string $reason,
        User $actor,
        string $idempotencyKey,
    ): PartyAdjustment {
        $this->authorize($actor);
        $adjustmentDate = CarbonImmutable::parse($adjustmentDate)->toDateString();
        $effect = PartyAdjustmentEffect::tryFrom($effect)
            ?? throw new DomainException('نوع تعدیل طرف‌حساب معتبر نیست.');
        $amount = Decimal::normalize($amount, Decimal::MONEY_SCALE);
        $reason = trim($reason);

        if (! Decimal::isPositive($amount)) {
            throw new DomainException('مبلغ تعدیل باید بزرگ‌تر از صفر باشد.');
        }

        if ($reason === '') {
            throw new DomainException('دلیل تعدیل طرف‌حساب الزامی است.');
        }

        $payload = [
            'store_id' => $store->id,
            'branch_id' => $branch->id,
            'adjustment_date' => $adjustmentDate,
            'party_id' => $partyId,
            'effect' => $effect->value,
            'gl_account_id' => $glAccountId,
            'amount' => $amount,
            'reason' => $reason,
        ];
        $hash = IdempotencyHasher::hash('party.adjustment', $payload);

        try {
            return DB::transaction(function () use (
                $store,
                $branch,
                $adjustmentDate,
                $partyId,
                $effect,
                $glAccountId,
                $amount,
                $reason,
                $actor,
                $idempotencyKey,
                $hash,
            ): PartyAdjustment {
                $existing = PartyAdjustment::query()
                    ->where('idempotency_key', $idempotencyKey)
                    ->lockForUpdate()
                    ->first();

                if ($existing !== null) {
                    if (! hash_equals($existing->request_hash, $hash)) {
                        throw new DomainException('کلید تکرارپذیری با درخواست متفاوت استفاده شده است.');
                    }

                    return $this->loadAdjustment($existing);
                }

                $context = $this->periods->lockCurrentOpenPeriod(
                    $store->id,
                    $branch->id,
                    $adjustmentDate,
                );
                $party = Party::query()
                    ->whereKey($partyId)
                    ->where('store_id', $store->id)
                    ->where('is_active', true)
                    ->lockForUpdate()
                    ->first();

                if ($party === null) {
                    throw new DomainException('طرف‌حساب تعدیل معتبر یا فعال نیست.');
                }

                $this->assertPartyRole($party, $effect);
                $glAccount = $this->glAccount($store, $glAccountId);
                $controlAccount = $this->controlAccount($store, $effect);
                $this->assertNonNegativeBalance(
                    $store,
                    $branch,
                    $party,
                    $controlAccount,
                    $effect,
                    $amount,
                    $adjustmentDate,
                );

                $adjustment = PartyAdjustment::query()->create([
                    'store_id' => $store->id,
                    'branch_id' => $branch->id,
                    'fiscal_year_id' => $context['fiscal_year']->id,
                    'accounting_period_id' => $context['period']->id,
                    'document_number' => $this->documentNumbers->next(
                        $store->id,
                        $branch->id,
                        $context['fiscal_year']->id,
                        DocumentType::PartyAdjustment,
                    ),
                    'adjustment_date' => $adjustmentDate,
                    'party_id' => $party->id,
                    'effect' => $effect,
                    'gl_account_id' => $glAccount->id,
                    'amount' => $amount,
                    'reason' => $reason,
                    'status' => 'posted',
                    'idempotency_key' => $idempotencyKey,
                    'request_hash' => $hash,
                    'created_by' => $actor->id,
                ]);

                $entry = $this->posting->post([
                    'store_id' => $store->id,
                    'branch_id' => $branch->id,
                    'fiscal_year_id' => $context['fiscal_year']->id,
                    'accounting_period_id' => $context['period']->id,
                    'entry_date' => $adjustmentDate,
                    'description' => "تعدیل طرف‌حساب {$adjustment->document_number}",
                    'source_type' => $adjustment->getMorphClass(),
                    'source_id' => $adjustment->id,
                    'created_by' => $actor->id,
                ], $this->journalLines($effect, $amount, $party, $glAccount, $controlAccount), $actor);

                $adjustment->forceFill(['journal_entry_id' => $entry->id])->save();

                $this->audit->record(
                    'party_adjustment_posted',
                    $adjustment,
                    [],
                    [
                        'document_number' => $adjustment->document_number,
                        'effect' => $effect->value,
                        'amount' => $amount,
                        'reason' => $reason,
                        'journal_entry_number' => $entry->entry_number,
                    ],
                    "ثبت تعدیل طرف‌حساب {$adjustment->document_number}",
                );

                return $this->loadAdjustment($adjustment->refresh());
            }, attempts: 3);
        } catch (UniqueConstraintViolationException $exception) {
            $existing = PartyAdjustment::query()
                ->where('idempotency_key', $idempotencyKey)
                ->first();

            if ($existing !== null && hash_equals($existing->request_hash, $hash)) {
                return $this->loadAdjustment($existing);
            }

            throw $exception;
        }
    }

    public function reverse(
        PartyAdjustment $adjustment,
        string $reason,
        User $actor,
    ): PartyAdjustment {
        $this->authorize($actor);
        $reason = trim($reason);

        if ($reason === '') {
            throw new DomainException('دلیل ابطال تعدیل طرف‌حساب الزامی است.');
        }

        return DB::transaction(function () use ($adjustment, $reason, $actor): PartyAdjustment {
            $locked = PartyAdjustment::query()
                ->whereKey($adjustment->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status !== 'posted' || $locked->reversal_entry_id !== null) {
                throw new DomainException('فقط تعدیل ثبت‌شده و ابطال‌نشده قابل ابطال است.');
            }

            $entry = $locked->journalEntry()->first();

            if ($entry === null || $entry->status !== JournalEntryStatus::Posted) {
                throw new DomainException('سند حسابداری تعدیل برای ابطال معتبر نیست.');
            }

            $this->periods->lockOpenPeriod(
                (int) $locked->store_id,
                (int) $locked->branch_id,
                (int) $entry->fiscal_year_id,
                $entry->entry_date->toDateString(),
            );

            $reversal = $this->posting->postReversal($entry, $actor, [
                'description' => "ابطال تعدیل طرف‌حساب {$locked->document_number} - {$reason}",
            ]);
            $locked->markReversed($reversal, $actor);

            $this->audit->record(
                'party_adjustment_reversed',
                $locked,
                ['status' => 'posted'],
                [
                    'status' => 'reversed',
                    'reversal_entry_id' => $reversal->id,
                    'reason' => $reason,
                ],
                "ابطال تعدیل طرف‌حساب {$locked->document_number}",
            );

            return $this->loadAdjustment($locked->refresh());
        }, attempts: 3);
    }

    /**
     * @return Collection<int, array{id: int, code: string, name: string}>
     */
    public function availableGlAccounts(Store $store): Collection
    {
        $controlCodes = $this->controlCodeMap($store);

        return Account::query()
            ->where('store_id', $store->id)
            ->where('level', AccountLevel::Subsidiary)
            ->where('is_active', true)
            ->where('requires_party', false)
            ->orderBy('code')
            ->get()
            ->filter(fn (Account $account): bool => ! isset($controlCodes[$account->code]))
            ->map(fn (Account $account): array => [
                'id' => (int) $account->id,
                'code' => $account->code,
                'name' => $account->name,
            ])
            ->values();
    }

    private function authorize(User $actor): void
    {
        if (! $actor->canManageParties() || ! $actor->canApproveJournalEntries()) {
            throw new AuthorizationException;
        }
    }

    private function assertPartyRole(Party $party, PartyAdjustmentEffect $effect): void
    {
        $hasProfile = $effect->isReceivable()
            ? Customer::query()->where('party_id', $party->id)->exists()
            : Supplier::query()->where('party_id', $party->id)->exists();

        if (! $hasProfile) {
            throw new DomainException(
                $effect->isReceivable()
                    ? 'طرف‌حساب انتخاب‌شده مشتری نیست و تعدیل دریافتنی برای آن مجاز نیست.'
                    : 'طرف‌حساب انتخاب‌شده تأمین‌کننده نیست و تعدیل پرداختنی برای آن مجاز نیست.',
            );
        }
    }

    private function glAccount(Store $store, int $glAccountId): Account
    {
        $account = Account::query()
            ->whereKey($glAccountId)
            ->where('store_id', $store->id)
            ->lockForUpdate()
            ->first();

        if ($account === null
            || ! $account->isSubsidiary()
            || ! $account->is_active
            || $account->requires_party) {
            throw new DomainException('حساب تعدیل باید معین، فعال و غیرکنترلی باشد.');
        }

        $controlCodes = $this->controlCodeMap($store);

        if (isset($controlCodes[$account->code])) {
            throw new DomainException('حساب تعدیل نمی‌تواند کنترلی باشد؛ یک حساب غیرکنترلی انتخاب کنید.');
        }

        return $account;
    }

    private function controlAccount(Store $store, PartyAdjustmentEffect $effect): Account
    {
        $key = $effect->isReceivable()
            ? 'accounts_receivable'
            : 'accounts_payable';
        $account = $this->settings->defaultAccount($key, $store->id);
        $locked = Account::query()
            ->whereKey($account->id)
            ->lockForUpdate()
            ->first();

        if ($locked === null || ! $locked->is_active) {
            throw new DomainException('حساب کنترل AR/AP فعال نیست.');
        }

        return $locked;
    }

    private function assertNonNegativeBalance(
        Store $store,
        Branch $branch,
        Party $party,
        Account $controlAccount,
        PartyAdjustmentEffect $effect,
        string $amount,
        string $date,
    ): void {
        if ($effect->isIncrease()) {
            return;
        }

        $totals = DB::table('journal_entry_lines as lines')
            ->join('journal_entries as entries', 'entries.id', '=', 'lines.journal_entry_id')
            ->where('lines.party_id', $party->id)
            ->where('lines.account_id', $controlAccount->id)
            ->where('entries.store_id', $store->id)
            ->where('entries.branch_id', $branch->id)
            ->where('entries.status', JournalEntryStatus::Posted)
            ->whereDate('entries.entry_date', '<=', $date)
            ->selectRaw('COALESCE(SUM(lines.debit), 0) as debit_total, COALESCE(SUM(lines.credit), 0) as credit_total')
            ->first();
        $debit = Decimal::normalize((string) ($totals->debit_total ?? 0), 2);
        $credit = Decimal::normalize((string) ($totals->credit_total ?? 0), 2);
        $balance = $effect->isReceivable()
            ? Decimal::subtract($debit, $credit, 2)
            : Decimal::subtract($credit, $debit, 2);

        if (Decimal::compare($balance, $amount, 2) < 0) {
            throw new DomainException('مانده AR/AP این طرف‌حساب برای این کاهش کافی نیست.');
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function journalLines(
        PartyAdjustmentEffect $effect,
        string $amount,
        Party $party,
        Account $glAccount,
        Account $controlAccount,
    ): array {
        $receivableLine = [
            'account_id' => $controlAccount->id,
            'party_id' => $party->id,
            'debit' => $effect === PartyAdjustmentEffect::IncreaseReceivable
                ? $amount
                : '0.00',
            'credit' => $effect === PartyAdjustmentEffect::DecreaseReceivable
                ? $amount
                : '0.00',
            'description' => $effect->label(),
            'cashflow_category' => 'non_cash',
        ];
        $glLine = [
            'account_id' => $glAccount->id,
            'debit' => in_array($effect, [
                PartyAdjustmentEffect::DecreaseReceivable,
                PartyAdjustmentEffect::IncreasePayable,
            ], true) ? $amount : '0.00',
            'credit' => in_array($effect, [
                PartyAdjustmentEffect::IncreaseReceivable,
                PartyAdjustmentEffect::DecreasePayable,
            ], true) ? $amount : '0.00',
            'description' => $effect->label(),
            'cashflow_category' => 'non_cash',
        ];

        if ($effect->isReceivable()) {
            return $effect === PartyAdjustmentEffect::IncreaseReceivable
                ? [$receivableLine, $glLine]
                : [$glLine, $receivableLine];
        }

        $payableLine = [
            'account_id' => $controlAccount->id,
            'party_id' => $party->id,
            'debit' => $effect === PartyAdjustmentEffect::DecreasePayable
                ? $amount
                : '0.00',
            'credit' => $effect === PartyAdjustmentEffect::IncreasePayable
                ? $amount
                : '0.00',
            'description' => $effect->label(),
            'cashflow_category' => 'non_cash',
        ];

        return $effect === PartyAdjustmentEffect::IncreasePayable
            ? [$glLine, $payableLine]
            : [$payableLine, $glLine];
    }

    /**
     * @return array<string, string>
     */
    private function controlCodeMap(Store $store): array
    {
        $keys = [
            'cash',
            'bank',
            'card',
            'accounts_receivable',
            'accounts_payable',
            'customer_advances',
            'supplier_advances',
            'inventory',
            'goods_in_transit',
            'vat_receivable',
            'vat_payable',
            'checks_receivable',
            'checks_payable',
            'opening_balance_equity',
        ];
        $map = [];

        foreach ($keys as $key) {
            try {
                $code = $this->settings->defaultAccountCode($key, $store->id);
            } catch (\Throwable) {
                continue;
            }

            if ($code !== '' && ! isset($map[$code])) {
                $map[$code] = $key;
            }
        }

        return $map;
    }

    private function loadAdjustment(PartyAdjustment $adjustment): PartyAdjustment
    {
        return $adjustment->load([
            'party',
            'glAccount',
            'journalEntry',
            'reversalEntry',
        ]);
    }
}
