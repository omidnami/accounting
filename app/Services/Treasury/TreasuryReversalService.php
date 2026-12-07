<?php

namespace App\Services\Treasury;

use App\Enums\JournalEntryStatus;
use App\Enums\TreasuryDocumentStatus;
use App\Enums\TreasuryReversalType;
use App\Models\Branch;
use App\Models\CapitalTransaction;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\Receipt;
use App\Models\ReceiptAllocation;
use App\Models\Store;
use App\Models\TreasuryAllocationBatch;
use App\Models\TreasuryAllocationLine;
use App\Models\TreasuryNettingBatch;
use App\Models\TreasuryReversal;
use App\Models\TreasuryTransfer;
use App\Models\TreasuryVoucher;
use App\Models\User;
use App\Services\Accounting\AccountingPeriodLockService;
use App\Services\Accounting\PostingService;
use App\Services\Audit\AuditLogService;
use App\Support\Decimal;
use App\Support\IdempotencyHasher;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

class TreasuryReversalService
{
    public function __construct(
        private readonly PostingService $posting,
        private readonly AccountingPeriodLockService $periods,
        private readonly AuditLogService $audit,
    ) {}

    public function reverse(
        Store $store,
        Branch $branch,
        string $documentType,
        int $documentId,
        string $reason,
        User $actor,
        string $idempotencyKey,
    ): TreasuryReversal {
        if (! $actor->canManageTreasury() || ! $actor->canApproveJournalEntries()) {
            throw new AuthorizationException;
        }

        $type = TreasuryReversalType::tryFrom($documentType)
            ?? throw new DomainException('نوع سند برای ابطال معتبر نیست.');
        $reason = trim($reason);

        if ($reason === '') {
            throw new DomainException('دلیل ابطال الزامی است.');
        }

        $payload = [
            'store_id' => $store->id,
            'branch_id' => $branch->id,
            'document_type' => $type->value,
            'document_id' => $documentId,
            'reason' => $reason,
        ];
        $hash = IdempotencyHasher::hash('treasury.reversal', $payload);

        try {
            return DB::transaction(function () use (
                $store,
                $branch,
                $type,
                $documentId,
                $reason,
                $actor,
                $idempotencyKey,
                $hash,
            ): TreasuryReversal {
                $existing = TreasuryReversal::query()
                    ->where('idempotency_key', $idempotencyKey)
                    ->lockForUpdate()
                    ->first();

                if ($existing !== null) {
                    if (! hash_equals($existing->request_hash, $hash)) {
                        throw new DomainException('کلید تکرارپذیری با درخواست متفاوت استفاده شده است.');
                    }

                    return $this->loadReversal($existing);
                }

                $alreadyReversed = TreasuryReversal::query()
                    ->where('document_type', $type->value)
                    ->where('document_id', $documentId)
                    ->lockForUpdate()
                    ->first();

                if ($alreadyReversed !== null) {
                    return $this->loadReversal($alreadyReversed);
                }

                [$document, $entry, $label, $number] = $this->resolveDocument(
                    $store,
                    $branch,
                    $type,
                    $documentId,
                );

                if ($entry->status !== JournalEntryStatus::Posted) {
                    throw new DomainException('سند حسابداری مرجع باید در وضعیت ثبت‌شده باشد.');
                }

                if ($entry->reversal()->exists()) {
                    throw new DomainException('این سند قبلاً برگشت خورده است.');
                }

                $this->periods->lockOpenPeriod(
                    $store->id,
                    $branch->id,
                    (int) $entry->fiscal_year_id,
                    $entry->entry_date->toDateString(),
                );

                $oldStatus = $document->getAttribute('status');
                $oldStatus = $oldStatus instanceof \BackedEnum
                    ? $oldStatus->value
                    : (string) $oldStatus;

                $this->reverseOperationalEffect($type, $document);

                $reversalEntry = $this->posting->postReversal($entry, $actor, [
                    'description' => "ابطال {$label} {$number} - {$reason}",
                ]);

                $reversal = TreasuryReversal::query()->create([
                    'store_id' => $store->id,
                    'branch_id' => $branch->id,
                    'document_type' => $type,
                    'document_id' => $documentId,
                    'original_journal_entry_id' => $entry->id,
                    'reversal_journal_entry_id' => $reversalEntry->id,
                    'reason' => $reason,
                    'status' => 'posted',
                    'idempotency_key' => $idempotencyKey,
                    'request_hash' => $hash,
                    'created_by' => $actor->id,
                ]);

                $this->audit->record(
                    'treasury_reversed',
                    $document,
                    ['status' => $oldStatus],
                    [
                        'status' => 'reversed',
                        'reversal_entry_id' => $reversalEntry->id,
                        'reason' => $reason,
                    ],
                    "ابطال {$label} {$number}",
                );

                return $this->loadReversal($reversal);
            }, attempts: 3);
        } catch (UniqueConstraintViolationException $exception) {
            $existing = TreasuryReversal::query()
                ->where('idempotency_key', $idempotencyKey)
                ->first();

            if ($existing !== null && hash_equals($existing->request_hash, $hash)) {
                return $this->loadReversal($existing);
            }

            $alreadyReversed = TreasuryReversal::query()
                ->where('document_type', $type->value)
                ->where('document_id', $documentId)
                ->first();

            if ($alreadyReversed !== null) {
                return $this->loadReversal($alreadyReversed);
            }

            throw $exception;
        }
    }

    /**
     * @return array{0: Model, 1: JournalEntry, 2: string, 3: string}
     */
    private function resolveDocument(
        Store $store,
        Branch $branch,
        TreasuryReversalType $type,
        int $documentId,
    ): array {
        if ($type === TreasuryReversalType::Receipt) {
            $receipt = Receipt::query()
                ->whereKey($documentId)
                ->where('store_id', $store->id)
                ->where('branch_id', $branch->id)
                ->lockForUpdate()
                ->first();

            if ($receipt === null) {
                throw new DomainException('سند دریافت پیدا نشد.');
            }

            if ($receipt->status !== TreasuryDocumentStatus::Confirmed) {
                throw new DomainException('فقط دریافت تأییدشده قابل ابطال است.');
            }

            if ($receipt->check_id !== null) {
                throw new DomainException('دریافت متصل به چک از مسیر ابطال چک قابل پیگیری است.');
            }

            $this->assertNoActiveAllocationBatch('receipt', $receipt->id);

            return [
                $receipt,
                $this->postedEntry($receipt),
                'دریافت',
                $receipt->receipt_number,
            ];
        }

        if ($type === TreasuryReversalType::Payment) {
            $payment = Payment::query()
                ->whereKey($documentId)
                ->where('store_id', $store->id)
                ->where('branch_id', $branch->id)
                ->lockForUpdate()
                ->first();

            if ($payment === null) {
                throw new DomainException('سند پرداخت پیدا نشد.');
            }

            if ($payment->status !== TreasuryDocumentStatus::Confirmed) {
                throw new DomainException('فقط پرداخت تأییدشده قابل ابطال است.');
            }

            if ($payment->check_id !== null) {
                throw new DomainException('پرداخت متصل به چک از مسیر ابطال چک قابل پیگیری است.');
            }

            $this->assertNoActiveAllocationBatch('payment', $payment->id);

            return [
                $payment,
                $this->postedEntry($payment),
                'پرداخت',
                $payment->payment_number,
            ];
        }

        if ($type === TreasuryReversalType::Allocation) {
            $batch = TreasuryAllocationBatch::query()
                ->whereKey($documentId)
                ->where('store_id', $store->id)
                ->where('branch_id', $branch->id)
                ->lockForUpdate()
                ->first();

            if ($batch === null || $batch->status !== 'posted') {
                throw new DomainException('فقط تخصیص ثبت‌شده و فعال قابل ابطال است.');
            }

            return [$batch, $this->postedEntry($batch), 'تخصیص وجه', "ALLOC-{$batch->id}"];
        }

        if ($type === TreasuryReversalType::Netting) {
            $batch = TreasuryNettingBatch::query()
                ->whereKey($documentId)
                ->where('store_id', $store->id)
                ->where('branch_id', $branch->id)
                ->lockForUpdate()
                ->first();

            if ($batch === null || $batch->status !== 'posted') {
                throw new DomainException('فقط تهاتر ثبت‌شده و فعال قابل ابطال است.');
            }

            return [$batch, $this->postedEntry($batch), 'تهاتر حساب‌ها', "NET-{$batch->id}"];
        }

        if ($type === TreasuryReversalType::Transfer) {
            $transfer = TreasuryTransfer::query()
                ->whereKey($documentId)
                ->where('store_id', $store->id)
                ->where('branch_id', $branch->id)
                ->lockForUpdate()
                ->first();

            if ($transfer === null || $transfer->status !== 'posted') {
                throw new DomainException('فقط انتقال وجه ثبت‌شده قابل ابطال است.');
            }

            return [
                $transfer,
                $this->postedEntry($transfer),
                'انتقال وجه',
                $transfer->transfer_number,
            ];
        }

        if ($type === TreasuryReversalType::Voucher) {
            $voucher = TreasuryVoucher::query()
                ->whereKey($documentId)
                ->where('store_id', $store->id)
                ->where('branch_id', $branch->id)
                ->lockForUpdate()
                ->first();

            if ($voucher === null || $voucher->status !== 'posted') {
                throw new DomainException('فقط سند هزینه/درآمد ثبت‌شده قابل ابطال است.');
            }

            return [
                $voucher,
                $this->postedEntry($voucher),
                'هزینه/سایر درآمد',
                $voucher->document_number,
            ];
        }

        $capital = CapitalTransaction::query()
            ->whereKey($documentId)
            ->where('store_id', $store->id)
            ->where('branch_id', $branch->id)
            ->lockForUpdate()
            ->first();

        if ($capital === null || $capital->status !== 'posted') {
            throw new DomainException('فقط تراکنش سرمایه ثبت‌شده قابل ابطال است.');
        }

        return [
            $capital,
            $this->postedEntry($capital),
            'آورده/برداشت سرمایه',
            $capital->document_number,
        ];
    }

    private function postedEntry(Model $document): JournalEntry
    {
        $entry = JournalEntry::query()
            ->where('source_type', $document->getMorphClass())
            ->where('source_id', $document->getKey())
            ->where('status', JournalEntryStatus::Posted)
            ->lockForUpdate()
            ->first();

        if ($entry === null) {
            throw new DomainException('سند حسابداری ثبت‌شده برای این سند پیدا نشد.');
        }

        return $entry;
    }

    private function assertNoActiveAllocationBatch(string $sourceType, int $sourceId): void
    {
        $exists = TreasuryAllocationLine::query()
            ->where('source_type', $sourceType)
            ->where('source_id', $sourceId)
            ->whereHas('batch', fn ($query) => $query->where('status', 'posted'))
            ->exists();

        if ($exists) {
            throw new DomainException('این سند در یک تخصیص فعال استفاده شده است؛ ابتدا تخصیص را ابطال کنید.');
        }
    }

    private function reverseOperationalEffect(TreasuryReversalType $type, Model $document): void
    {
        if ($type === TreasuryReversalType::Receipt) {
            /** @var Receipt $document */
            $invoiceIds = ReceiptAllocation::query()
                ->where('receipt_id', $document->id)
                ->pluck('invoice_id')
                ->unique()
                ->values()
                ->all();
            $document->markReversed();
            $this->syncInvoices($invoiceIds);

            return;
        }

        if ($type === TreasuryReversalType::Payment) {
            /** @var Payment $document */
            $invoiceIds = PaymentAllocation::query()
                ->where('payment_id', $document->id)
                ->pluck('invoice_id')
                ->unique()
                ->values()
                ->all();
            $document->markReversed();
            $this->syncInvoices($invoiceIds);

            return;
        }

        if ($type === TreasuryReversalType::Allocation) {
            /** @var TreasuryAllocationBatch $document */
            $lines = $document->lines()->orderBy('id')->get();
            $invoiceIds = $lines->pluck('invoice_id')->unique()->values()->all();

            foreach ($lines as $line) {
                $this->releaseAllocationLine($line);
            }

            $document->forceFill(['status' => 'reversed'])->save();
            $this->syncInvoices($invoiceIds);

            return;
        }

        if ($type === TreasuryReversalType::Netting) {
            /** @var TreasuryNettingBatch $document */
            $invoiceIds = $document->lines()
                ->pluck('invoice_id')
                ->unique()
                ->values()
                ->all();
            $document->forceFill(['status' => 'reversed'])->save();
            $this->syncInvoices($invoiceIds);

            return;
        }

        if ($type === TreasuryReversalType::Transfer) {
            /** @var TreasuryTransfer $document */
            $document->markReversed();

            return;
        }

        if ($type === TreasuryReversalType::Voucher) {
            /** @var TreasuryVoucher $document */
            $document->markReversed();

            return;
        }

        /** @var CapitalTransaction $document */
        $document->markReversed();
    }

    private function releaseAllocationLine(TreasuryAllocationLine $line): void
    {
        $isReceipt = $line->source_type === 'receipt';
        $allocation = $isReceipt
            ? ReceiptAllocation::query()
                ->where('receipt_id', $line->source_id)
                ->where('invoice_id', $line->invoice_id)
                ->lockForUpdate()
                ->first()
            : PaymentAllocation::query()
                ->where('payment_id', $line->source_id)
                ->where('invoice_id', $line->invoice_id)
                ->lockForUpdate()
                ->first();

        if ($allocation === null) {
            throw new DomainException('تخصیص متناظر با سند ابطال پیدا نشد.');
        }

        if (Decimal::compare($allocation->amount, $line->amount, 2) < 0) {
            throw new DomainException('مانده تخصیص برای ابطال کافی نیست.');
        }

        $remaining = Decimal::subtract($allocation->amount, $line->amount, 2);

        $allocation->authorizeChange();
        $allocation->amount = $remaining;
        $allocation->save();
    }

    /**
     * @param  array<int, int>  $invoiceIds
     */
    private function syncInvoices(array $invoiceIds): void
    {
        if ($invoiceIds === []) {
            return;
        }

        $invoices = Invoice::query()
            ->whereIn('id', $invoiceIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        foreach ($invoices as $invoice) {
            $invoice->syncSettlementStatus();
        }
    }

    private function loadReversal(TreasuryReversal $reversal): TreasuryReversal
    {
        return $reversal->load([
            'originalJournalEntry',
            'reversalJournalEntry',
        ]);
    }
}
