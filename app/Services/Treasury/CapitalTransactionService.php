<?php

namespace App\Services\Treasury;

use App\Enums\AccountType;
use App\Enums\CapitalSettlementType;
use App\Enums\CapitalTransactionKind;
use App\Models\Account;
use App\Models\Branch;
use App\Models\CapitalTransaction;
use App\Models\Party;
use App\Models\Store;
use App\Models\TreasuryAccount;
use App\Models\User;
use App\Services\Accounting\AccountingPeriodLockService;
use App\Services\Accounting\DimensionService;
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
use Illuminate\Support\Facades\DB;

class CapitalTransactionService
{
    public function __construct(
        private readonly PostingService $posting,
        private readonly DocumentNumberService $documentNumbers,
        private readonly AccountingPeriodLockService $periods,
        private readonly SettingService $settings,
        private readonly DimensionService $dimensions,
        private readonly AuditLogService $audit,
    ) {}

    public function post(
        Store $store,
        Branch $branch,
        string $transactionDate,
        string $kind,
        string $settlementType,
        ?int $treasuryAccountId,
        ?int $assetAccountId,
        ?int $partyId,
        string|int|float $amount,
        ?string $reference,
        ?string $description,
        User $actor,
        string $idempotencyKey,
    ): CapitalTransaction {
        if (! $actor->canManageTreasury()) {
            throw new AuthorizationException;
        }

        $transactionDate = CarbonImmutable::parse($transactionDate)->toDateString();
        $kindEnum = CapitalTransactionKind::tryFrom($kind)
            ?? throw new DomainException('نوع تراکنش سرمایه معتبر نیست.');
        $settlement = CapitalSettlementType::tryFrom($settlementType)
            ?? throw new DomainException('روش تسویهٔ تراکنش سرمایه معتبر نیست.');
        $amount = Decimal::normalize($amount, Decimal::MONEY_SCALE);
        $reference = $this->nullableText($reference);
        $description = $this->nullableText($description);

        if (! Decimal::isPositive($amount)) {
            throw new DomainException('مبلغ تراکنش سرمایه باید بزرگ‌تر از صفر باشد.');
        }

        if ($settlement === CapitalSettlementType::Cash && $treasuryAccountId === null) {
            throw new DomainException('برای تراکنش نقدی یا بانکی، حساب خزانه الزامی است.');
        }

        if ($settlement === CapitalSettlementType::NonCash && $assetAccountId === null) {
            throw new DomainException('برای تراکنش غیرنقدی، حساب دارایی الزامی است.');
        }

        $effectiveTreasuryId = $settlement === CapitalSettlementType::Cash
            ? $treasuryAccountId
            : null;
        $effectiveAssetId = $settlement === CapitalSettlementType::NonCash
            ? $assetAccountId
            : null;
        $payload = [
            'store_id' => $store->id,
            'branch_id' => $branch->id,
            'transaction_date' => $transactionDate,
            'kind' => $kindEnum->value,
            'settlement_type' => $settlement->value,
            'treasury_account_id' => $effectiveTreasuryId,
            'asset_account_id' => $effectiveAssetId,
            'party_id' => $partyId,
            'amount' => $amount,
            'reference' => $reference,
            'description' => $description,
        ];
        $hash = IdempotencyHasher::hash('treasury.capital', $payload);

        try {
            return DB::transaction(function () use (
                $store,
                $branch,
                $transactionDate,
                $kindEnum,
                $settlement,
                $effectiveTreasuryId,
                $effectiveAssetId,
                $partyId,
                $amount,
                $reference,
                $description,
                $actor,
                $idempotencyKey,
                $hash,
            ): CapitalTransaction {
                $existing = CapitalTransaction::query()
                    ->where('idempotency_key', $idempotencyKey)
                    ->lockForUpdate()
                    ->first();

                if ($existing !== null) {
                    if (! hash_equals($existing->request_hash, $hash)) {
                        throw new DomainException('کلید تکرارپذیری با درخواست متفاوت استفاده شده است.');
                    }

                    return $this->loadTransaction($existing);
                }

                $context = $this->periods->lockCurrentOpenPeriod(
                    $store->id,
                    $branch->id,
                    $transactionDate,
                );

                $treasury = $settlement === CapitalSettlementType::Cash
                    ? $this->lockTreasuryAccount($store, $branch, $effectiveTreasuryId)
                    : null;
                $asset = $settlement === CapitalSettlementType::NonCash
                    ? $this->lockAssetAccount($store, $effectiveAssetId)
                    : null;
                $party = $partyId !== null
                    ? $this->activeParty($store, $partyId)
                    : null;

                $transaction = CapitalTransaction::query()->create([
                    'store_id' => $store->id,
                    'branch_id' => $branch->id,
                    'fiscal_year_id' => $context['fiscal_year']->id,
                    'accounting_period_id' => $context['period']->id,
                    'document_number' => $this->documentNumbers->next(
                        $store->id,
                        $branch->id,
                        $context['fiscal_year']->id,
                        $kindEnum->documentType(),
                    ),
                    'transaction_date' => $transactionDate,
                    'kind' => $kindEnum,
                    'settlement_type' => $settlement,
                    'treasury_account_id' => $treasury?->id,
                    'asset_account_id' => $asset?->id,
                    'party_id' => $party?->id,
                    'amount' => $amount,
                    'reference' => $reference,
                    'description' => $description,
                    'status' => 'posted',
                    'idempotency_key' => $idempotencyKey,
                    'request_hash' => $hash,
                    'created_by' => $actor->id,
                ]);

                $entry = $this->posting->post(
                    [
                        'store_id' => $store->id,
                        'branch_id' => $branch->id,
                        'fiscal_year_id' => $context['fiscal_year']->id,
                        'accounting_period_id' => $context['period']->id,
                        'entry_date' => $transactionDate,
                        'description' => "{$kindEnum->label()} {$transaction->document_number}",
                        'source_type' => $transaction->getMorphClass(),
                        'source_id' => $transaction->id,
                        'created_by' => $actor->id,
                    ],
                    $this->journalLines(
                        $store,
                        $kindEnum,
                        $settlement,
                        $treasury,
                        $asset,
                        $party,
                        $amount,
                    ),
                    $actor,
                );

                $transaction->forceFill(['journal_entry_id' => $entry->id])->save();

                $this->audit->record(
                    'posted',
                    $transaction,
                    [],
                    [
                        'document_number' => $transaction->document_number,
                        'kind' => $kindEnum->value,
                        'settlement_type' => $settlement->value,
                        'amount' => $amount,
                        'journal_entry_number' => $entry->entry_number,
                    ],
                    "ثبت {$kindEnum->label()} {$transaction->document_number}",
                );

                return $this->loadTransaction($transaction->refresh());
            }, attempts: 3);
        } catch (UniqueConstraintViolationException $exception) {
            $existing = CapitalTransaction::query()
                ->where('idempotency_key', $idempotencyKey)
                ->first();

            if ($existing !== null && hash_equals($existing->request_hash, $hash)) {
                return $this->loadTransaction($existing);
            }

            throw $exception;
        }
    }

    private function lockTreasuryAccount(
        Store $store,
        Branch $branch,
        ?int $treasuryAccountId,
    ): TreasuryAccount {
        $treasury = TreasuryAccount::query()
            ->whereKey($treasuryAccountId)
            ->where('store_id', $store->id)
            ->where('branch_id', $branch->id)
            ->lockForUpdate()
            ->first();

        if ($treasury === null || ! $treasury->is_active) {
            throw new DomainException('حساب خزانهٔ تراکنش سرمایه معتبر یا فعال نیست.');
        }

        if (! $treasury->glAccount()->where('is_active', true)->exists()) {
            throw new DomainException('حساب دفتر کل خزانهٔ تراکنش سرمایه فعال نیست.');
        }

        return $treasury;
    }

    private function lockAssetAccount(Store $store, ?int $assetAccountId): Account
    {
        $asset = Account::query()
            ->whereKey($assetAccountId)
            ->where('store_id', $store->id)
            ->lockForUpdate()
            ->first();

        if ($asset === null
            || ! $asset->isSubsidiary()
            || ! $asset->is_active
            || $asset->type !== AccountType::Asset
            || $asset->requires_party
            || ! str_starts_with($asset->code, '12')) {
            throw new DomainException('حساب دارایی غیرنقدی باید معین، فعال، غیرجاری و بدون طرف‌حساب باشد.');
        }

        return $asset;
    }

    private function activeParty(Store $store, int $partyId): Party
    {
        $party = Party::query()
            ->whereKey($partyId)
            ->where('store_id', $store->id)
            ->where('is_active', true)
            ->first();

        if ($party === null) {
            throw new DomainException('طرف‌حساب تراکنش سرمایه معتبر یا فعال نیست.');
        }

        return $party;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function journalLines(
        Store $store,
        CapitalTransactionKind $kind,
        CapitalSettlementType $settlement,
        ?TreasuryAccount $treasury,
        ?Account $asset,
        ?Party $party,
        string $amount,
    ): array {
        $equityAccount = $kind === CapitalTransactionKind::Contribution
            ? $this->settings->defaultAccountId('capital', $store->id)
            : $this->settings->defaultAccountId('drawings', $store->id);
        $equityLine = [
            'account_id' => $equityAccount,
            'party_id' => $party?->id,
            'debit' => $kind === CapitalTransactionKind::Withdrawal ? $amount : '0.00',
            'credit' => $kind === CapitalTransactionKind::Contribution ? $amount : '0.00',
            'description' => $kind->label(),
            'cashflow_category' => 'non_cash',
        ];

        if ($settlement === CapitalSettlementType::Cash) {
            $treasuryLine = [
                'account_id' => $treasury?->gl_account_id,
                'debit' => $kind === CapitalTransactionKind::Contribution ? $amount : '0.00',
                'credit' => $kind === CapitalTransactionKind::Withdrawal ? $amount : '0.00',
                'description' => $kind->label(),
                'cashflow_category' => 'financing',
                'dimensions' => $this->treasuryDimensions($store, $treasury),
            ];

            return $kind === CapitalTransactionKind::Contribution
                ? [$treasuryLine, $equityLine]
                : [$equityLine, $treasuryLine];
        }

        $assetLine = [
            'account_id' => $asset?->id,
            'debit' => $kind === CapitalTransactionKind::Contribution ? $amount : '0.00',
            'credit' => $kind === CapitalTransactionKind::Withdrawal ? $amount : '0.00',
            'description' => $kind->label(),
            'cashflow_category' => 'non_cash',
        ];

        return $kind === CapitalTransactionKind::Contribution
            ? [$assetLine, $equityLine]
            : [$equityLine, $assetLine];
    }

    /**
     * @return array<int, array{dimension_type_id: int, dimension_value_id: int}>
     */
    private function treasuryDimensions(Store $store, ?TreasuryAccount $treasury): array
    {
        if ($treasury === null) {
            return [];
        }

        $type = $this->dimensions->type('treasury_account');
        $value = $this->dimensions->treasuryValue($store, $treasury);

        return [[
            'dimension_type_id' => $type->id,
            'dimension_value_id' => $value->id,
        ]];
    }

    private function loadTransaction(CapitalTransaction $transaction): CapitalTransaction
    {
        return $transaction->load([
            'treasuryAccount',
            'assetAccount',
            'party',
            'journalEntry',
        ]);
    }

    private function nullableText(?string $value): ?string
    {
        $value = $value === null ? null : trim($value);

        return $value === '' ? null : $value;
    }
}
