<?php

namespace App\Services\Invoices;

use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Models\InventoryMovement;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Services\Inventory\InventoryReservationService;
use App\Services\Purchasing\PurchaseService;
use DomainException;
use Illuminate\Support\Facades\DB;

class InvoiceDeletionService
{
    public function __construct(
        private readonly InventoryReservationService $reservations,
        private readonly PurchaseService $purchases,
    ) {}

    public function deleteDraft(
        Invoice $invoice,
        InvoiceType $type,
        int $storeId,
        int $branchId,
    ): void {
        DB::transaction(function () use ($invoice, $type, $storeId, $branchId): void {
            $locked = Invoice::query()
                ->whereKey($invoice->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->type !== $type
                || (int) $locked->store_id !== $storeId
                || (int) $locked->branch_id !== $branchId) {
                abort(404);
            }

            if ($locked->status !== InvoiceStatus::Draft) {
                throw new DomainException('فقط پیش‌نویس فاکتور قابل حذف است.');
            }

            if ($locked->type === InvoiceType::Quotation
                && Invoice::query()->where('source_quotation_id', $locked->id)->exists()) {
                throw new DomainException('این پیش‌فاکتور به فاکتور تبدیل شده و قابل حذف نیست.');
            }

            if (in_array($locked->type, [InvoiceType::Sales, InvoiceType::Quotation], true)
                && Invoice::query()
                    ->where('supply_for_invoice_id', $locked->id)
                    ->where('is_supply_draft', true)
                    ->whereNotIn('status', [InvoiceStatus::Draft, InvoiceStatus::Cancelled])
                    ->exists()) {
                throw new DomainException(
                    'این فروش خرید تأمین قطعی دارد؛ برای حفظ ردگیری، حذف آن مجاز نیست.',
                );
            }

            $hasDependencies = JournalEntry::query()
                ->where('source_type', $locked->getMorphClass())
                ->where('source_id', $locked->id)
                ->exists()
                || InventoryMovement::query()
                    ->where('source_type', $locked->getMorphClass())
                    ->where('source_id', $locked->id)
                    ->exists()
                || $locked->childInvoices()->exists()
                || $locked->receiptAllocations()->exists()
                || $locked->paymentAllocations()->exists();

            if ($hasDependencies) {
                throw new DomainException(
                    'این فاکتور سابقهٔ مالی یا انباری دارد و حذف پیش‌نویس آن مجاز نیست.',
                );
            }

            $this->purchases->deleteDraftSupplyFor($locked);

            if ($locked->is_supply_draft) {
                $this->purchases->recordSupplyDraftDeletion(
                    $locked,
                    'حذف مستقیم پیشنویس تأمین',
                );
            }

            if ($locked->source_quotation_id !== null) {
                $quotation = Invoice::query()
                    ->whereKey($locked->source_quotation_id)
                    ->lockForUpdate()
                    ->first();

                if ($quotation !== null && $quotation->status === InvoiceStatus::Draft) {
                    $this->reservations->reassignSource($locked, $quotation);
                } else {
                    $this->reservations->releaseForSource($locked);
                }
            } else {
                $this->reservations->releaseForSource($locked);
            }

            $locked->delete();
        }, attempts: 3);
    }
}
