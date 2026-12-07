<?php

namespace App\Services\Accounting;

use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Enums\TreasuryDocumentStatus;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\FiscalYear;
use App\Models\Invoice;
use App\Models\Party;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\Receipt;
use App\Models\ReceiptAllocation;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\TreasuryAllocationBatch;
use App\Models\TreasuryAllocationLine;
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

class AdvanceAllocationService
{
    public function __construct(
        private readonly PostingService $posting,
        private readonly SettingService $settings,
        private readonly CustomerReceivableService $receivables,
        private readonly SupplierPayableService $payables,
    ) {}

    /**
     * @param  array<int, array{source_id: int, invoice_id: int, amount: string|int|float}>  $lines
     */
    public function allocate(
        Store $store,
        Branch $branch,
        FiscalYear $fiscalYear,
        string $direction,
        int $partyId,
        string $allocationDate,
        array $lines,
        User $actor,
        string $idempotencyKey,
    ): TreasuryAllocationBatch {
        $this->authorize($actor, $direction);
        $allocationDate = CarbonImmutable::parse($allocationDate)->toDateString();

        $canonical = collect($lines)
            ->map(fn (array $line): array => [
                'source_id' => (int) $line['source_id'],
                'invoice_id' => (int) $line['invoice_id'],
                'amount' => Decimal::normalize($line['amount'], Decimal::MONEY_SCALE),
            ])
            ->sortBy([['source_id', 'asc'], ['invoice_id', 'asc']])
            ->values()
            ->all();

        if ($canonical === []) {
            throw new DomainException('تخصیص باید حداقل یک ردیف داشته باشد.');
        }

        $pairs = collect($canonical)
            ->map(fn (array $line): string => $line['source_id'].':'.$line['invoice_id']);

        if ($pairs->duplicates()->isNotEmpty()) {
            throw new DomainException('یک منبع و فاکتور نمی‌تواند چند بار در یک تخصیص باشد.');
        }

        $total = collect($canonical)->reduce(
            fn (string $sum, array $line): string => Decimal::add($sum, $line['amount'], 2),
            '0.00',
        );

        if (! Decimal::isPositive($total)) {
            throw new DomainException('جمع تخصیص باید بزرگ‌تر از صفر باشد.');
        }

        $payload = [
            'store_id' => $store->id,
            'branch_id' => $branch->id,
            'fiscal_year_id' => $fiscalYear->id,
            'direction' => $direction,
            'party_id' => $partyId,
            'allocation_date' => $allocationDate,
            'lines' => $canonical,
        ];
        $hash = IdempotencyHasher::hash('treasury.allocation', $payload);

        try {
            return DB::transaction(function () use (
                $store,
                $branch,
                $fiscalYear,
                $direction,
                $partyId,
                $allocationDate,
                $canonical,
                $actor,
                $idempotencyKey,
                $hash,
                $total,
            ): TreasuryAllocationBatch {
                $existing = TreasuryAllocationBatch::query()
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

                if ($party === null) {
                    throw new DomainException('طرف‌حساب تخصیص معتبر نیست.');
                }

                $period = $fiscalYear->periods()
                    ->whereDate('starts_on', '<=', $allocationDate)
                    ->whereDate('ends_on', '>=', $allocationDate)
                    ->first();

                if ($period === null) {
                    throw new DomainException('برای تاریخ تخصیص دوره مالی پیدا نشد.');
                }

                $sourceIds = collect($canonical)->pluck('source_id')->unique()->values();
                $invoiceIds = collect($canonical)->pluck('invoice_id')->unique()->values();
                $sources = $this->lockSources($direction, $sourceIds->all(), $store->id, $branch->id);
                $invoices = Invoice::query()
                    ->whereIn('id', $invoiceIds->all())
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

                $remainingSources = collect($sources)
                    ->map(fn ($source): string => $source->unallocatedAmount())
                    ->all();
                $remainingInvoices = [];
                $allocationRows = [];

                foreach ($canonical as $line) {
                    $source = $sources[$line['source_id']] ?? null;
                    $invoice = $invoices->get($line['invoice_id']);
                    $amount = $line['amount'];

                    if ($source === null
                        || $source->status !== TreasuryDocumentStatus::Confirmed
                        || $this->sourcePartyId($source) !== $partyId) {
                        throw new DomainException('سند Advance انتخاب‌شده معتبر یا تأییدشده نیست.');
                    }

                    if ($invoice === null
                        || ! in_array($invoice->status, [
                            InvoiceStatus::Confirmed,
                            InvoiceStatus::PartiallyPaid,
                        ], true)
                        || (int) $invoice->branch_id !== $branch->id) {
                        throw new DomainException('فاکتور انتخاب‌شده برای تخصیص معتبر نیست.');
                    }

                    $expectedType = $direction === 'customer' ? InvoiceType::Sales : InvoiceType::Purchase;
                    $partyColumn = $direction === 'customer' ? 'customer_id' : 'supplier_id';

                    if ($invoice->type !== $expectedType
                        || (int) $invoice->{$partyColumn} !== $this->partyEntityId($direction, $partyId)) {
                        throw new DomainException('فاکتور انتخاب‌شده متعلق به این طرف‌حساب نیست.');
                    }

                    if (! Decimal::isPositive($amount)) {
                        throw new DomainException('مبلغ هر ردیف تخصیص باید بزرگ‌تر از صفر باشد.');
                    }

                    if (Decimal::compare($amount, $remainingSources[$source->id], 2) > 0) {
                        throw new DomainException('مبلغ تخصیص از مانده Advance بیشتر است.');
                    }

                    $remainingInvoices[$invoice->id] ??= $direction === 'customer'
                        ? $this->receivables->outstandingForInvoice($invoice, true)
                        : $this->payables->outstandingForInvoice($invoice, true);

                    if (Decimal::compare($amount, $remainingInvoices[$invoice->id], 2) > 0) {
                        throw new DomainException('مبلغ تخصیص از مانده فاکتور بیشتر است.');
                    }

                    $remainingSources[$source->id] = Decimal::subtract(
                        $remainingSources[$source->id],
                        $amount,
                        2,
                    );
                    $remainingInvoices[$invoice->id] = Decimal::subtract(
                        $remainingInvoices[$invoice->id],
                        $amount,
                        2,
                    );

                    $allocationRows[] = [
                        'source_type' => $direction === 'customer' ? 'receipt' : 'payment',
                        'source_id' => $source->id,
                        'invoice_id' => $invoice->id,
                        'amount' => $amount,
                    ];
                }

                $batch = TreasuryAllocationBatch::query()->create([
                    'store_id' => $store->id,
                    'branch_id' => $branch->id,
                    'fiscal_year_id' => $fiscalYear->id,
                    'accounting_period_id' => $period->id,
                    'direction' => $direction,
                    'party_id' => $partyId,
                    'allocation_date' => $allocationDate,
                    'amount' => $total,
                    'idempotency_key' => $idempotencyKey,
                    'request_hash' => $hash,
                    'status' => 'posted',
                    'created_by' => $actor->id,
                ]);

                foreach ($allocationRows as $row) {
                    TreasuryAllocationLine::query()->create(['batch_id' => $batch->id, ...$row]);

                    if ($row['source_type'] === 'receipt') {
                        $allocation = ReceiptAllocation::query()->firstOrNew([
                            'receipt_id' => $row['source_id'],
                            'invoice_id' => $row['invoice_id'],
                        ]);
                        $allocation->authorizeChange();
                        $allocation->amount = Decimal::add($allocation->amount ?? 0, $row['amount'], 2);
                        $allocation->save();
                    } else {
                        $allocation = PaymentAllocation::query()->firstOrNew([
                            'payment_id' => $row['source_id'],
                            'invoice_id' => $row['invoice_id'],
                        ]);
                        $allocation->authorizeChange();
                        $allocation->amount = Decimal::add($allocation->amount ?? 0, $row['amount'], 2);
                        $allocation->save();
                    }
                }

                $isCustomer = $direction === 'customer';
                $entry = $this->posting->post([
                    'store_id' => $store->id,
                    'branch_id' => $branch->id,
                    'fiscal_year_id' => $fiscalYear->id,
                    'accounting_period_id' => $period->id,
                    'entry_date' => $allocationDate,
                    'description' => 'تخصیص Advance به فاکتورها',
                    'source_type' => $batch->getMorphClass(),
                    'source_id' => $batch->id,
                    'created_by' => $actor->id,
                ], [
                    [
                        'account_id' => $this->settings->defaultAccountId(
                            $isCustomer ? 'customer_advances' : 'accounts_payable',
                            $store->id,
                        ),
                        'party_id' => $partyId,
                        'debit' => $total,
                        'credit' => '0.00',
                        'description' => $isCustomer ? 'مصرف پیش‌دریافت مشتری' : 'تسویه بدهی تأمین‌کننده',
                    ],
                    [
                        'account_id' => $this->settings->defaultAccountId(
                            $isCustomer ? 'accounts_receivable' : 'supplier_advances',
                            $store->id,
                        ),
                        'party_id' => $partyId,
                        'debit' => '0.00',
                        'credit' => $total,
                        'description' => $isCustomer ? 'کاهش مطالبات مشتری' : 'مصرف پیش‌پرداخت تأمین‌کننده',
                    ],
                ], $actor);

                $batch->forceFill(['journal_entry_id' => $entry->id])->save();

                foreach ($invoices as $invoice) {
                    $invoice->syncSettlementStatus();
                }

                return $batch->refresh()->load(['lines.invoice', 'party', 'journalEntry']);
            }, attempts: 3);
        } catch (UniqueConstraintViolationException) {
            $existing = TreasuryAllocationBatch::query()
                ->where('idempotency_key', $idempotencyKey)
                ->first();

            if ($existing !== null) {
                return $existing->load(['lines.invoice', 'party', 'journalEntry']);
            }

            throw new DomainException('تخصیص با این کلید تکرارپذیری قبلاً ثبت شده است.');
        }
    }

    private function authorize(User $actor, string $direction): void
    {
        $allowed = $direction === 'customer'
            ? $actor->canManageReceipts()
            : $actor->canManagePayments();

        if (! $allowed) {
            throw new AuthorizationException;
        }
    }

    private function partyEntityId(string $direction, int $partyId): int
    {
        return $direction === 'customer'
            ? (int) Customer::query()->where('party_id', $partyId)->value('id')
            : (int) Supplier::query()->where('party_id', $partyId)->value('id');
    }

    /**
     * @param  array<int, int>  $ids
     * @return array<int, Receipt|Payment>
     */
    private function lockSources(
        string $direction,
        array $ids,
        int $storeId,
        int $branchId,
    ): array {
        $query = $direction === 'customer'
            ? Receipt::query()
            : Payment::query();

        return $query
            ->whereIn('id', $ids)
            ->where('store_id', $storeId)
            ->where('branch_id', $branchId)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id')
            ->all();
    }

    private function sourcePartyId(Receipt|Payment $source): int
    {
        return $source instanceof Receipt
            ? (int) $source->customer?->party_id
            : (int) $source->supplier?->party_id;
    }
}
