<?php

namespace App\Services\Accounting;

use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\FiscalYear;
use App\Models\Invoice;
use App\Models\Party;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\TreasuryNettingBatch;
use App\Models\TreasuryNettingLine;
use App\Models\User;
use App\Services\Purchasing\SupplierPayableService;
use App\Services\Sales\CustomerReceivableService;
use App\Support\Decimal;
use App\Support\IdempotencyHasher;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

class NettingService
{
    public function __construct(
        private readonly PostingService $posting,
        private readonly SettingService $settings,
        private readonly CustomerReceivableService $receivables,
        private readonly SupplierPayableService $payables,
    ) {}

    /**
     * @param  array<int, array{side: string, invoice_id: int, amount: string|int|float}>  $lines
     */
    public function allocate(
        Store $store,
        Branch $branch,
        FiscalYear $fiscalYear,
        int $partyId,
        string $nettingDate,
        array $lines,
        User $actor,
        string $idempotencyKey,
    ): TreasuryNettingBatch {
        if (! $actor->canManageTreasury()) {
            throw new AuthorizationException;
        }

        $nettingDate = CarbonImmutable::parse($nettingDate)->toDateString();
        $canonical = collect($lines)
            ->map(fn (array $line): array => [
                'side' => $line['side'] === 'payable' ? 'payable' : 'receivable',
                'invoice_id' => (int) $line['invoice_id'],
                'amount' => Decimal::normalize($line['amount'], 2),
            ])
            ->sortBy([['side', 'asc'], ['invoice_id', 'asc']])
            ->values()
            ->all();

        if ($canonical === []) {
            throw new DomainException('تهاتر باید حداقل یک ردیف داشته باشد.');
        }

        $pairs = collect($canonical)->map(fn (array $line): string => $line['side'].':'.$line['invoice_id']);

        if ($pairs->duplicates()->isNotEmpty()) {
            throw new DomainException('یک فاکتور نمی‌تواند چند بار در یک سمت تهاتر باشد.');
        }

        $receivable = collect($canonical)->where('side', 'receivable')->reduce(
            fn (string $sum, array $line): string => Decimal::add($sum, $line['amount'], 2),
            '0.00',
        );
        $payable = collect($canonical)->where('side', 'payable')->reduce(
            fn (string $sum, array $line): string => Decimal::add($sum, $line['amount'], 2),
            '0.00',
        );

        if (! Decimal::isPositive($receivable) || ! Decimal::isPositive($payable)) {
            throw new DomainException('تهاتر باید هر دو سمت دریافتنی و پرداختنی را داشته باشد.');
        }

        if (Decimal::compare($receivable, $payable, 2) !== 0) {
            throw new DomainException('جمع دو سمت تهاتر باید برابر باشد.');
        }

        $amount = $receivable;
        $payload = [
            'store_id' => $store->id,
            'branch_id' => $branch->id,
            'fiscal_year_id' => $fiscalYear->id,
            'party_id' => $partyId,
            'netting_date' => $nettingDate,
            'lines' => $canonical,
        ];
        $hash = IdempotencyHasher::hash('treasury.netting', $payload);

        try {
            return DB::transaction(function () use (
                $store,
                $branch,
                $fiscalYear,
                $partyId,
                $nettingDate,
                $canonical,
                $actor,
                $idempotencyKey,
                $hash,
                $amount,
            ): TreasuryNettingBatch {
                $existing = TreasuryNettingBatch::query()
                    ->where('idempotency_key', $idempotencyKey)
                    ->lockForUpdate()
                    ->first();

                if ($existing !== null) {
                    if (! hash_equals($existing->request_hash, $hash)) {
                        throw new DomainException('کلید تکرارپذیری با درخواست متفاوت استفاده شده است.');
                    }

                    return $existing->load(['lines.invoice', 'party', 'journalEntry']);
                }

                $party = Party::query()
                    ->whereKey($partyId)
                    ->where('store_id', $store->id)
                    ->first();

                $customer = Customer::query()->where('party_id', $partyId)->first();
                $supplier = Supplier::query()->where('party_id', $partyId)->first();

                if ($party === null || $customer === null || $supplier === null) {
                    throw new DomainException('طرف‌حساب تهاتر باید هم مشتری و هم تأمین‌کننده باشد.');
                }

                $period = $fiscalYear->periods()
                    ->whereDate('starts_on', '<=', $nettingDate)
                    ->whereDate('ends_on', '>=', $nettingDate)
                    ->first();

                if ($period === null) {
                    throw new DomainException('برای تاریخ تهاتر دوره مالی پیدا نشد.');
                }

                $invoiceIds = collect($canonical)->pluck('invoice_id')->unique()->values();
                $invoices = Invoice::query()
                    ->whereIn('id', $invoiceIds->all())
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');
                $remainingInvoices = [];
                $rows = [];

                foreach ($canonical as $line) {
                    $invoice = $invoices->get($line['invoice_id']);
                    $amountLine = $line['amount'];

                    if ($invoice === null
                        || ! in_array($invoice->status, [
                            InvoiceStatus::Confirmed,
                            InvoiceStatus::PartiallyPaid,
                        ], true)
                        || (int) $invoice->branch_id !== $branch->id) {
                        throw new DomainException('فاکتور تهاتر معتبر نیست.');
                    }

                    if ($line['side'] === 'receivable'
                        && ($invoice->type !== InvoiceType::Sales
                            || (int) $invoice->customer_id !== (int) $customer->id)) {
                        throw new DomainException('فاکتور دریافتنی تهاتر معتبر نیست.');
                    }

                    if ($line['side'] === 'payable'
                        && ($invoice->type !== InvoiceType::Purchase
                            || (int) $invoice->supplier_id !== (int) $supplier->id)) {
                        throw new DomainException('فاکتور پرداختنی تهاتر معتبر نیست.');
                    }

                    if (! Decimal::isPositive($amountLine)) {
                        throw new DomainException('مبلغ هر ردیف تهاتر باید بزرگ‌تر از صفر باشد.');
                    }

                    $remainingInvoices[$invoice->id] ??= $line['side'] === 'receivable'
                        ? $this->receivables->outstandingForInvoice($invoice, true)
                        : $this->payables->outstandingForInvoice($invoice, true);

                    if (Decimal::compare($amountLine, $remainingInvoices[$invoice->id], 2) > 0) {
                        throw new DomainException('مبلغ تهاتر از مانده فاکتور بیشتر است.');
                    }

                    $remainingInvoices[$invoice->id] = Decimal::subtract(
                        $remainingInvoices[$invoice->id],
                        $amountLine,
                        2,
                    );
                    $rows[] = [
                        'side' => $line['side'],
                        'invoice_id' => $invoice->id,
                        'amount' => $amountLine,
                    ];
                }

                $batch = TreasuryNettingBatch::query()->create([
                    'store_id' => $store->id,
                    'branch_id' => $branch->id,
                    'fiscal_year_id' => $fiscalYear->id,
                    'accounting_period_id' => $period->id,
                    'party_id' => $partyId,
                    'netting_date' => $nettingDate,
                    'amount' => $amount,
                    'idempotency_key' => $idempotencyKey,
                    'request_hash' => $hash,
                    'status' => 'posted',
                    'created_by' => $actor->id,
                ]);

                foreach ($rows as $row) {
                    TreasuryNettingLine::query()->create(['batch_id' => $batch->id, ...$row]);
                }

                $entry = $this->posting->post([
                    'store_id' => $store->id,
                    'branch_id' => $branch->id,
                    'fiscal_year_id' => $fiscalYear->id,
                    'accounting_period_id' => $period->id,
                    'entry_date' => $nettingDate,
                    'description' => 'تهاتر حساب‌های دریافتنی و پرداختنی',
                    'source_type' => $batch->getMorphClass(),
                    'source_id' => $batch->id,
                    'created_by' => $actor->id,
                ], [
                    [
                        'account_id' => $this->settings->defaultAccountId('accounts_payable', $store->id),
                        'party_id' => $partyId,
                        'debit' => $amount,
                        'credit' => '0.00',
                        'description' => 'کاهش بدهی تأمین‌کننده از تهاتر',
                    ],
                    [
                        'account_id' => $this->settings->defaultAccountId('accounts_receivable', $store->id),
                        'party_id' => $partyId,
                        'debit' => '0.00',
                        'credit' => $amount,
                        'description' => 'کاهش مطالبات مشتری از تهاتر',
                    ],
                ], $actor);

                $batch->forceFill(['journal_entry_id' => $entry->id])->save();

                foreach ($invoices as $invoice) {
                    $invoice->syncSettlementStatus();
                }

                return $batch->refresh()->load(['lines.invoice', 'party', 'journalEntry']);
            }, attempts: 3);
        } catch (UniqueConstraintViolationException) {
            $existing = TreasuryNettingBatch::query()
                ->where('idempotency_key', $idempotencyKey)
                ->first();

            if ($existing !== null) {
                return $existing->load(['lines.invoice', 'party', 'journalEntry']);
            }

            throw new DomainException('تهاتر با این کلید تکرارپذیری قبلاً ثبت شده است.');
        }
    }
}
