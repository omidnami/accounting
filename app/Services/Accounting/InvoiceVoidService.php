<?php

namespace App\Services\Accounting;

use App\Enums\InventoryMovementType;
use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Enums\JournalEntryStatus;
use App\Models\InventoryMovement;
use App\Models\InventoryMovementBatch;
use App\Models\Invoice;
use App\Models\InvoiceVoid;
use App\Models\JournalEntry;
use App\Models\PaymentAllocation;
use App\Models\ReceiptAllocation;
use App\Models\ReturnRefund;
use App\Models\TreasuryAllocationLine;
use App\Models\TreasuryNettingLine;
use App\Models\User;
use App\Services\Audit\AuditLogService;
use App\Services\Inventory\InventoryService;
use App\Support\IdempotencyHasher;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

class InvoiceVoidService
{
    public function __construct(
        private readonly PostingService $posting,
        private readonly AccountingPeriodLockService $periods,
        private readonly InventoryService $inventory,
        private readonly AuditLogService $audit,
    ) {}

    public function void(
        Invoice $invoice,
        string $reason,
        User $actor,
        string $idempotencyKey,
    ): InvoiceVoid {
        $this->authorize($actor, $invoice);
        $reason = trim($reason);

        if ($reason === '') {
            throw new DomainException('دلیل ابطال فاکتور الزامی است.');
        }

        $payload = [
            'invoice_id' => $invoice->id,
            'reason' => $reason,
        ];
        $hash = IdempotencyHasher::hash('invoice.void', $payload);

        try {
            return DB::transaction(function () use (
                $invoice,
                $reason,
                $actor,
                $idempotencyKey,
                $hash,
            ): InvoiceVoid {
                $existing = InvoiceVoid::query()
                    ->where('idempotency_key', $idempotencyKey)
                    ->lockForUpdate()
                    ->first();

                if ($existing !== null) {
                    if (! hash_equals($existing->request_hash, $hash)) {
                        throw new DomainException('کلید تکرارپذیری با درخواست متفاوت استفاده شده است.');
                    }

                    return $this->loadVoid($existing);
                }

                $existingForInvoice = InvoiceVoid::query()
                    ->where('invoice_id', $invoice->id)
                    ->lockForUpdate()
                    ->first();

                if ($existingForInvoice !== null) {
                    return $this->loadVoid($existingForInvoice);
                }

                $locked = Invoice::query()
                    ->with(['items'])
                    ->whereKey($invoice->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                if (! in_array($locked->type, [InvoiceType::Sales, InvoiceType::Purchase], true)
                    || ! in_array($locked->status, [
                        InvoiceStatus::Confirmed,
                        InvoiceStatus::PartiallyPaid,
                        InvoiceStatus::Paid,
                    ], true)) {
                    throw new DomainException('فقط فاکتور قطعی فروش یا خرید قابل ابطال است.');
                }

                $this->assertNoDependencies($locked);

                $entry = JournalEntry::query()
                    ->where('source_type', $locked->getMorphClass())
                    ->where('source_id', $locked->id)
                    ->where('status', JournalEntryStatus::Posted)
                    ->lockForUpdate()
                    ->first();

                if ($entry === null) {
                    throw new DomainException('سند حسابداری ثبت‌شدهٔ فاکتور پیدا نشد.');
                }

                if ($entry->reversal()->exists()) {
                    throw new DomainException('این فاکتور قبلاً برگشت خورده است.');
                }

                $this->periods->lockOpenPeriod(
                    (int) $locked->store_id,
                    (int) $locked->branch_id,
                    (int) $entry->fiscal_year_id,
                    $entry->entry_date->toDateString(),
                );

                $oldStatus = $locked->status->value;
                $void = InvoiceVoid::query()->create([
                    'store_id' => $locked->store_id,
                    'branch_id' => $locked->branch_id,
                    'invoice_id' => $locked->id,
                    'reason' => $reason,
                    'status' => 'posted',
                    'original_journal_entry_id' => $entry->id,
                    'idempotency_key' => $idempotencyKey,
                    'request_hash' => $hash,
                    'created_by' => $actor->id,
                    'voided_at' => now(),
                ]);

                $this->reverseInventory($locked, $void, $actor);

                $reversal = $this->posting->postReversal($entry, $actor, [
                    'description' => "ابطال فاکتور {$locked->invoice_number} - {$reason}",
                ]);
                $void->linkReversal($reversal);
                $locked->markReversed();

                $this->audit->record(
                    'invoice_voided',
                    $locked,
                    ['status' => $oldStatus],
                    [
                        'status' => InvoiceStatus::Reversed->value,
                        'reason' => $reason,
                        'reversal_entry_id' => $reversal->id,
                    ],
                    "ابطال فاکتور {$locked->invoice_number}",
                );

                return $this->loadVoid($void->refresh());
            }, attempts: 3);
        } catch (UniqueConstraintViolationException $exception) {
            $existing = InvoiceVoid::query()
                ->where('idempotency_key', $idempotencyKey)
                ->first()
                ?? InvoiceVoid::query()->where('invoice_id', $invoice->id)->first();

            if ($existing !== null) {
                return $this->loadVoid($existing);
            }

            throw $exception;
        }
    }

    private function authorize(User $actor, Invoice $invoice): void
    {
        $allowed = match ($invoice->type) {
            InvoiceType::Sales => $actor->canConfirmSales(),
            InvoiceType::Purchase => $actor->canManagePurchases(),
            default => false,
        };

        if (! $allowed || ! $actor->canApproveJournalEntries()) {
            throw new AuthorizationException;
        }
    }

    private function assertNoDependencies(Invoice $invoice): void
    {
        if (Invoice::query()->where('parent_invoice_id', $invoice->id)->exists()) {
            throw new DomainException('فاکتور دارای برگشت است و ابتدا باید برگشت‌ها تعیین تکلیف شوند.');
        }

        if (ReceiptAllocation::query()
            ->where('invoice_id', $invoice->id)
            ->where('amount', '>', 0)
            ->exists()
            || PaymentAllocation::query()
                ->where('invoice_id', $invoice->id)
                ->where('amount', '>', 0)
                ->exists()) {
            throw new DomainException('فاکتور دارای تخصیص دریافت/پرداخت فعال است و قابل ابطال نیست.');
        }

        if (TreasuryAllocationLine::query()
            ->where('invoice_id', $invoice->id)
            ->whereHas('batch', fn ($query) => $query->where('status', 'posted'))
            ->exists()) {
            throw new DomainException('فاکتور در یک تخصیص Advance فعال استفاده شده است.');
        }

        $side = $invoice->type === InvoiceType::Sales ? 'receivable' : 'payable';

        if (TreasuryNettingLine::query()
            ->where('invoice_id', $invoice->id)
            ->where('side', $side)
            ->whereHas('batch', fn ($query) => $query->where('status', 'posted'))
            ->exists()) {
            throw new DomainException('فاکتور در تهاتر فعال استفاده شده است.');
        }

        if (ReturnRefund::query()
            ->where(function ($query) use ($invoice): void {
                $query->where('original_invoice_id', $invoice->id)
                    ->orWhere('source_invoice_id', $invoice->id);
            })
            ->where('status', 'posted')
            ->exists()) {
            throw new DomainException('فاکتور دارای Refund ثبت‌شده است و قابل ابطال نیست.');
        }
    }

    private function reverseInventory(Invoice $invoice, InvoiceVoid $void, User $actor): void
    {
        $isSales = $invoice->type === InvoiceType::Sales;
        $movements = InventoryMovement::query()
            ->where('source_type', $invoice->getMorphClass())
            ->where('source_id', $invoice->id)
            ->where('movement_type', $isSales
                ? InventoryMovementType::Sale
                : InventoryMovementType::Purchase)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        foreach ($movements as $movement) {
            $laterExists = InventoryMovement::query()
                ->where('warehouse_id', $movement->warehouse_id)
                ->where('product_id', $movement->product_id)
                ->where(function ($query) use ($movement): void {
                    $query->whereDate('movement_date', '>', $movement->movement_date)
                        ->orWhere(function ($query) use ($movement): void {
                            $query->whereDate('movement_date', $movement->movement_date)
                                ->where('id', '>', $movement->id);
                        });
                })
                ->where(function ($query) use ($invoice): void {
                    $query->whereNull('source_type')
                        ->orWhere('source_type', '!=', $invoice->getMorphClass())
                        ->orWhereNull('source_id')
                        ->orWhere('source_id', '!=', $invoice->id);
                })
                ->where(function ($query) use ($void): void {
                    $query->whereNull('source_type')
                        ->orWhere('source_type', '!=', $void->getMorphClass())
                        ->orWhereNull('source_id')
                        ->orWhere('source_id', '!=', $void->id);
                })
                ->exists();

            if ($laterExists) {
                throw new DomainException('ابطال فاکتور فقط زمانی مجاز است که برای کالاهای آن گردش بعدی ثبت نشده باشد.');
            }

            $batchAllocations = InventoryMovementBatch::query()
                ->where('inventory_movement_id', $movement->id)
                ->get(['product_batch_id', 'quantity', 'unit_cost', 'total_cost'])
                ->map(fn (InventoryMovementBatch $allocation): array => [
                    'product_batch_id' => (int) $allocation->product_batch_id,
                    'quantity' => (string) $allocation->quantity,
                    'unit_cost' => (string) $allocation->unit_cost,
                    'total_cost' => (string) $allocation->total_cost,
                ])
                ->all();
            $serialIds = $movement->serialAssignments()
                ->pluck('product_serial_id')
                ->map(fn ($id): int => (int) $id)
                ->all();

            if ($isSales) {
                $this->inventory->receive(
                    warehouseId: (int) $movement->warehouse_id,
                    productId: (int) $movement->product_id,
                    quantity: (string) $movement->quantity,
                    unitCost: (string) $movement->unit_cost,
                    movementDate: $movement->movement_date->toDateString(),
                    idempotencyKey: "invoice-void:{$void->id}:movement:{$movement->id}",
                    movementType: InventoryMovementType::SalesReturn,
                    source: $void,
                    createdBy: $actor->id,
                    reference: $invoice->invoice_number,
                    description: 'برگشت موجودی از ابطال فاکتور فروش',
                    exactTotalCost: (string) $movement->total_cost,
                    serialIds: $serialIds,
                    batchAllocations: $batchAllocations,
                    costSourceMovement: $movement,
                );
            } else {
                $this->inventory->issue(
                    warehouseId: (int) $movement->warehouse_id,
                    productId: (int) $movement->product_id,
                    quantity: (string) $movement->quantity,
                    movementDate: $movement->movement_date->toDateString(),
                    idempotencyKey: "invoice-void:{$void->id}:movement:{$movement->id}",
                    movementType: InventoryMovementType::PurchaseReturn,
                    source: $void,
                    createdBy: $actor->id,
                    reference: $invoice->invoice_number,
                    description: 'خروج موجودی از ابطال فاکتور خرید',
                    serialIds: $serialIds,
                    batchAllocations: $batchAllocations,
                    exactTotalCost: (string) $movement->total_cost,
                    costSourceMovement: $movement,
                );
            }
        }
    }

    private function loadVoid(InvoiceVoid $void): InvoiceVoid
    {
        return $void->load([
            'invoice',
            'originalJournalEntry',
            'reversalJournalEntry',
        ]);
    }
}
