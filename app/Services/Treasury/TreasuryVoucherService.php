<?php

namespace App\Services\Treasury;

use App\Enums\AccountType;
use App\Enums\TreasurySettlementType;
use App\Enums\TreasuryVoucherKind;
use App\Models\Account;
use App\Models\Branch;
use App\Models\DimensionValue;
use App\Models\Party;
use App\Models\Store;
use App\Models\TreasuryAccount;
use App\Models\TreasuryVoucher;
use App\Models\TreasuryVoucherLine;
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
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class TreasuryVoucherService
{
    public function __construct(
        private readonly PostingService $posting,
        private readonly DocumentNumberService $documentNumbers,
        private readonly AccountingPeriodLockService $periods,
        private readonly SettingService $settings,
        private readonly DimensionService $dimensions,
        private readonly AuditLogService $audit,
    ) {}

    /**
     * @param  array<int, array{
     *     account_id: int, amount: string|int|float, tax_rate?: string|int|float|null,
     *     description?: string|null, cost_center_id?: int|null, profit_center_id?: int|null
     * }>  $lines
     */
    public function post(
        Store $store,
        Branch $branch,
        string $voucherDate,
        string $kind,
        string $settlementType,
        ?int $treasuryAccountId,
        ?int $partyId,
        ?string $reference,
        ?string $description,
        array $lines,
        User $actor,
        string $idempotencyKey,
    ): TreasuryVoucher {
        if (! $actor->canManageTreasury()) {
            throw new AuthorizationException;
        }

        $voucherDate = CarbonImmutable::parse($voucherDate)->toDateString();
        $kindEnum = TreasuryVoucherKind::tryFrom($kind)
            ?? throw new DomainException('نوع سند هزینه یا درآمد معتبر نیست.');
        $settlement = TreasurySettlementType::tryFrom($settlementType)
            ?? throw new DomainException('روش تسویهٔ سند معتبر نیست.');
        $reference = $this->nullableText($reference);
        $description = $this->nullableText($description);
        $lines = $this->canonicalLines($lines);

        if ($lines === []) {
            throw new DomainException('سند باید حداقل یک ردیف داشته باشد.');
        }

        $effectivePartyId = $kindEnum === TreasuryVoucherKind::OtherIncome
            && $settlement === TreasurySettlementType::Accrued
                ? $partyId
                : null;

        if ($settlement === TreasurySettlementType::Cash && $treasuryAccountId === null) {
            throw new DomainException('برای سند نقدی یا بانکی، حساب خزانه الزامی است.');
        }

        if ($settlement === TreasurySettlementType::Accrued
            && $kindEnum === TreasuryVoucherKind::OtherIncome
            && $effectivePartyId === null) {
            throw new DomainException('برای سایر درآمد تعهدی، طرف‌حساب بدهکار الزامی است.');
        }

        $subtotal = '0.00';
        $taxTotal = '0.00';
        $total = '0.00';

        foreach ($lines as $line) {
            $subtotal = Decimal::add($subtotal, $line['amount'], 2);
            $taxTotal = Decimal::add($taxTotal, $line['tax_amount'], 2);
            $total = Decimal::add($total, $line['line_total'], 2);
        }

        $payload = [
            'store_id' => $store->id,
            'branch_id' => $branch->id,
            'voucher_date' => $voucherDate,
            'kind' => $kindEnum->value,
            'settlement_type' => $settlement->value,
            'treasury_account_id' => $settlement === TreasurySettlementType::Cash
                ? $treasuryAccountId
                : null,
            'party_id' => $effectivePartyId,
            'reference' => $reference,
            'description' => $description,
            'lines' => $lines,
        ];
        $hash = IdempotencyHasher::hash('treasury.voucher', $payload);

        try {
            return DB::transaction(function () use (
                $store,
                $branch,
                $voucherDate,
                $kindEnum,
                $settlement,
                $treasuryAccountId,
                $effectivePartyId,
                $reference,
                $description,
                $lines,
                $subtotal,
                $taxTotal,
                $total,
                $actor,
                $idempotencyKey,
                $hash,
            ): TreasuryVoucher {
                $existing = TreasuryVoucher::query()
                    ->where('idempotency_key', $idempotencyKey)
                    ->lockForUpdate()
                    ->first();

                if ($existing !== null) {
                    if (! hash_equals($existing->request_hash, $hash)) {
                        throw new DomainException('کلید تکرارپذیری با درخواست متفاوت استفاده شده است.');
                    }

                    return $this->loadVoucher($existing);
                }

                $context = $this->periods->lockCurrentOpenPeriod(
                    $store->id,
                    $branch->id,
                    $voucherDate,
                );

                $treasury = $settlement === TreasurySettlementType::Cash
                    ? $this->lockTreasuryAccount($store, $branch, $treasuryAccountId)
                    : null;
                $party = $effectivePartyId !== null
                    ? $this->activeParty($store, $effectivePartyId)
                    : null;
                $accounts = $this->lockLineAccounts($store, $kindEnum, $lines);
                $centers = $this->centerValues($store, $branch, $lines);

                $voucher = TreasuryVoucher::query()->create([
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
                    'voucher_date' => $voucherDate,
                    'kind' => $kindEnum,
                    'settlement_type' => $settlement,
                    'treasury_account_id' => $treasury?->id,
                    'party_id' => $party?->id,
                    'reference' => $reference,
                    'description' => $description,
                    'subtotal' => $subtotal,
                    'tax_total' => $taxTotal,
                    'total' => $total,
                    'status' => 'posted',
                    'idempotency_key' => $idempotencyKey,
                    'request_hash' => $hash,
                    'created_by' => $actor->id,
                ]);

                $lineRows = [];

                foreach ($lines as $index => $line) {
                    $account = $accounts->get($line['account_id']);
                    $cost = $line['cost_center_id'] !== null
                        ? $centers->get($line['cost_center_id'])
                        : null;
                    $profit = $line['profit_center_id'] !== null
                        ? $centers->get($line['profit_center_id'])
                        : null;

                    if ($account === null) {
                        throw new DomainException('حساب یکی از ردیف‌های سند معتبر نیست.');
                    }

                    $row = TreasuryVoucherLine::query()->create([
                        'voucher_id' => $voucher->id,
                        'account_id' => $account->id,
                        'description' => $line['description'],
                        'amount' => $line['amount'],
                        'tax_rate' => $line['tax_rate'],
                        'tax_amount' => $line['tax_amount'],
                        'line_total' => $line['line_total'],
                        'cost_center_dimension_value_id' => $cost?->id,
                        'profit_center_dimension_value_id' => $profit?->id,
                        'cost_center_code_snapshot' => $cost?->code,
                        'cost_center_name_snapshot' => $cost?->name,
                        'profit_center_code_snapshot' => $profit?->code,
                        'profit_center_name_snapshot' => $profit?->name,
                        'sort_order' => $index + 1,
                    ]);
                    $lineRows[] = [
                        'row' => $row,
                        'account' => $account,
                        'cost' => $cost,
                        'profit' => $profit,
                    ];
                }

                $entry = $this->posting->post(
                    [
                        'store_id' => $store->id,
                        'branch_id' => $branch->id,
                        'fiscal_year_id' => $context['fiscal_year']->id,
                        'accounting_period_id' => $context['period']->id,
                        'entry_date' => $voucherDate,
                        'description' => $kindEnum->label().' '.$voucher->document_number,
                        'source_type' => $voucher->getMorphClass(),
                        'source_id' => $voucher->id,
                        'created_by' => $actor->id,
                    ],
                    $this->journalLines(
                        $store,
                        $kindEnum,
                        $settlement,
                        $treasury,
                        $party,
                        $total,
                        $taxTotal,
                        $lineRows,
                    ),
                    $actor,
                );

                $voucher->forceFill(['journal_entry_id' => $entry->id])->save();

                $this->audit->record(
                    'posted',
                    $voucher,
                    [],
                    [
                        'document_number' => $voucher->document_number,
                        'kind' => $kindEnum->value,
                        'settlement_type' => $settlement->value,
                        'total' => $total,
                        'journal_entry_number' => $entry->entry_number,
                    ],
                    "ثبت {$kindEnum->label()} {$voucher->document_number}",
                );

                return $this->loadVoucher($voucher->refresh());
            }, attempts: 3);
        } catch (UniqueConstraintViolationException $exception) {
            $existing = TreasuryVoucher::query()
                ->where('idempotency_key', $idempotencyKey)
                ->first();

            if ($existing !== null && hash_equals($existing->request_hash, $hash)) {
                return $this->loadVoucher($existing);
            }

            throw $exception;
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $lines
     * @return array<int, array{
     *     account_id: int, amount: string, tax_rate: string, tax_amount: string,
     *     line_total: string, description: string|null, cost_center_id: int|null,
     *     profit_center_id: int|null
     * }>
     */
    private function canonicalLines(array $lines): array
    {
        $canonical = [];

        foreach ($lines as $line) {
            $accountId = (int) ($line['account_id'] ?? 0);
            $amount = Decimal::normalize($line['amount'] ?? 0, 2);
            $taxRate = Decimal::normalize($line['tax_rate'] ?? 0, 2);

            if ($accountId <= 0) {
                throw new DomainException('حساب هر ردیف سند الزامی است.');
            }

            if (! Decimal::isPositive($amount)) {
                throw new DomainException('مبلغ هر ردیف سند باید بزرگ‌تر از صفر باشد.');
            }

            if (Decimal::compare($taxRate, '0', 2) < 0
                || Decimal::compare($taxRate, '100', 2) > 0) {
                throw new DomainException('نرخ مالیات هر ردیف باید بین صفر و صد درصد باشد.');
            }

            $taxAmount = Decimal::divide(
                Decimal::multiply($amount, $taxRate, 4),
                '100',
                2,
            );

            $canonical[] = [
                'account_id' => $accountId,
                'amount' => $amount,
                'tax_rate' => $taxRate,
                'tax_amount' => $taxAmount,
                'line_total' => Decimal::add($amount, $taxAmount, 2),
                'description' => $this->nullableText($line['description'] ?? null),
                'cost_center_id' => $this->nullableId($line['cost_center_id'] ?? null),
                'profit_center_id' => $this->nullableId($line['profit_center_id'] ?? null),
            ];
        }

        usort($canonical, fn (array $left, array $right): int => strcmp(
            implode(':', [
                $left['account_id'],
                $left['cost_center_id'] ?? 0,
                $left['profit_center_id'] ?? 0,
                $left['amount'],
                $left['description'] ?? '',
            ]),
            implode(':', [
                $right['account_id'],
                $right['cost_center_id'] ?? 0,
                $right['profit_center_id'] ?? 0,
                $right['amount'],
                $right['description'] ?? '',
            ]),
        ));

        return $canonical;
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
            throw new DomainException('حساب خزانهٔ سند معتبر یا فعال نیست.');
        }

        if (! $treasury->glAccount()->where('is_active', true)->exists()) {
            throw new DomainException('حساب دفتر کل خزانهٔ سند فعال نیست.');
        }

        return $treasury;
    }

    private function activeParty(Store $store, int $partyId): Party
    {
        $party = Party::query()
            ->whereKey($partyId)
            ->where('store_id', $store->id)
            ->where('is_active', true)
            ->first();

        if ($party === null) {
            throw new DomainException('طرف‌حساب سند معتبر یا فعال نیست.');
        }

        return $party;
    }

    /**
     * @param  array<int, array<string, mixed>>  $lines
     * @return Collection<int, Account>
     */
    private function lockLineAccounts(Store $store, TreasuryVoucherKind $kind, array $lines): Collection
    {
        $ids = collect($lines)->pluck('account_id')->unique()->values();
        $accounts = Account::query()
            ->whereIn('id', $ids->all())
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');
        $expectedType = $kind === TreasuryVoucherKind::Expense
            ? AccountType::Expense
            : AccountType::Revenue;

        foreach ($ids as $id) {
            $account = $accounts->get($id);

            if ($account === null
                || (int) $account->store_id !== (int) $store->id
                || ! $account->isSubsidiary()
                || ! $account->is_active
                || $account->type !== $expectedType) {
                throw new DomainException(
                    $kind === TreasuryVoucherKind::Expense
                        ? 'حساب هر ردیف هزینه باید معین، فعال و از نوع هزینه باشد.'
                        : 'حساب هر ردیف درآمد باید معین، فعال و از نوع درآمد باشد.',
                );
            }

            if ($account->requires_party) {
                throw new DomainException('حساب ردیف سند نباید نیازمند طرف‌حساب باشد.');
            }
        }

        return $accounts;
    }

    /**
     * @param  array<int, array<string, mixed>>  $lines
     * @return Collection<int, DimensionValue>
     */
    private function centerValues(Store $store, Branch $branch, array $lines): Collection
    {
        $ids = collect($lines)
            ->flatMap(fn (array $line): array => [
                $line['cost_center_id'] ?? null,
                $line['profit_center_id'] ?? null,
            ])
            ->filter()
            ->unique()
            ->values();

        if ($ids->isEmpty()) {
            return collect();
        }

        $values = DimensionValue::query()
            ->with('type:id,code')
            ->whereIn('id', $ids->all())
            ->where('store_id', $store->id)
            ->where('is_active', true)
            ->get()
            ->keyBy('id');

        foreach ($lines as $line) {
            foreach ([
                'cost_center_id' => 'cost_center',
                'profit_center_id' => 'profit_center',
            ] as $field => $typeCode) {
                $id = $line[$field] ?? null;

                if ($id === null) {
                    continue;
                }

                $value = $values->get($id);

                if ($value === null
                    || $value->type?->code !== $typeCode
                    || ($value->branch_id !== null
                        && (int) $value->branch_id !== (int) $branch->id)) {
                    throw new DomainException('مرکز هزینه یا مرکز سود انتخاب‌شده معتبر نیست.');
                }
            }
        }

        return $values;
    }

    /**
     * @param  array<int, array{row: TreasuryVoucherLine, account: Account, cost: DimensionValue|null, profit: DimensionValue|null}>  $lineRows
     * @return array<int, array<string, mixed>>
     */
    private function journalLines(
        Store $store,
        TreasuryVoucherKind $kind,
        TreasurySettlementType $settlement,
        ?TreasuryAccount $treasury,
        ?Party $party,
        string $total,
        string $taxTotal,
        array $lineRows,
    ): array {
        $lines = [];

        if ($kind === TreasuryVoucherKind::OtherIncome) {
            if ($settlement === TreasurySettlementType::Cash) {
                $lines[] = [
                    'account_id' => $treasury?->gl_account_id,
                    'debit' => $total,
                    'credit' => '0.00',
                    'description' => 'دریافت سایر درآمد',
                    'cashflow_category' => 'operating',
                    'dimensions' => $this->treasuryDimensions($store, $treasury),
                ];
            } else {
                $lines[] = [
                    'account_id' => $this->settings->defaultAccountId('accounts_receivable', $store->id),
                    'party_id' => $party?->id,
                    'debit' => $total,
                    'credit' => '0.00',
                    'description' => 'مطالبات سایر درآمد',
                    'cashflow_category' => 'non_cash',
                ];
            }

            if (Decimal::isPositive($taxTotal)) {
                $lines[] = [
                    'account_id' => $this->settings->defaultAccountId('vat_payable', $store->id),
                    'debit' => '0.00',
                    'credit' => $taxTotal,
                    'description' => 'مالیات سایر درآمد',
                    'cashflow_category' => 'non_cash',
                ];
            }

            foreach ($lineRows as $line) {
                $lines[] = [
                    'account_id' => $line['account']->id,
                    'debit' => '0.00',
                    'credit' => $line['row']->amount,
                    'description' => $line['row']->description ?? 'سایر درآمد',
                    'cashflow_category' => 'non_cash',
                    'dimensions' => $this->centerDimensions($line['cost'], $line['profit']),
                ];
            }

            return $lines;
        }

        foreach ($lineRows as $line) {
            $lines[] = [
                'account_id' => $line['account']->id,
                'debit' => $line['row']->amount,
                'credit' => '0.00',
                'description' => $line['row']->description ?? 'هزینه',
                'cashflow_category' => 'non_cash',
                'dimensions' => $this->centerDimensions($line['cost'], $line['profit']),
            ];
        }

        if (Decimal::isPositive($taxTotal)) {
            $lines[] = [
                'account_id' => $this->settings->defaultAccountId('vat_receivable', $store->id),
                'debit' => $taxTotal,
                'credit' => '0.00',
                'description' => 'مالیات خرید قابل بازیافت',
                'cashflow_category' => 'non_cash',
            ];
        }

        if ($settlement === TreasurySettlementType::Cash) {
            $lines[] = [
                'account_id' => $treasury?->gl_account_id,
                'debit' => '0.00',
                'credit' => $total,
                'description' => 'پرداخت هزینه',
                'cashflow_category' => 'operating',
                'dimensions' => $this->treasuryDimensions($store, $treasury),
            ];
        } else {
            $lines[] = [
                'account_id' => $this->settings->defaultAccountId('accrued_expenses', $store->id),
                'debit' => '0.00',
                'credit' => $total,
                'description' => 'هزینهٔ تعهدی',
                'cashflow_category' => 'non_cash',
            ];
        }

        return $lines;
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

    /**
     * @return array<int, array{dimension_type_id: int, dimension_value_id: int}>
     */
    private function centerDimensions(?DimensionValue $cost, ?DimensionValue $profit): array
    {
        $dimensions = [];

        if ($cost !== null) {
            $dimensions[] = [
                'dimension_type_id' => $cost->dimension_type_id,
                'dimension_value_id' => $cost->id,
            ];
        }

        if ($profit !== null) {
            $dimensions[] = [
                'dimension_type_id' => $profit->dimension_type_id,
                'dimension_value_id' => $profit->id,
            ];
        }

        return $dimensions;
    }

    private function loadVoucher(TreasuryVoucher $voucher): TreasuryVoucher
    {
        return $voucher->load([
            'lines.account',
            'lines.costCenter',
            'lines.profitCenter',
            'treasuryAccount',
            'party',
            'journalEntry',
        ]);
    }

    private function nullableText(?string $value): ?string
    {
        $value = $value === null ? null : trim($value);

        return $value === '' ? null : $value;
    }

    private function nullableId(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        $id = (int) $value;

        return $id > 0 ? $id : null;
    }
}
