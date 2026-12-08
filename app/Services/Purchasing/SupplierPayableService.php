<?php

namespace App\Services\Purchasing;

use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Enums\TreasuryDocumentStatus;
use App\Models\Invoice;
use App\Models\PaymentAllocation;
use App\Models\ReturnRefund;
use App\Models\Supplier;
use App\Models\TreasuryNettingLine;
use App\Support\Decimal;
use Illuminate\Database\Eloquent\Collection;

class SupplierPayableService
{
    public function supplierOutstanding(Supplier $supplier): string
    {
        $invoices = Invoice::query()
            ->where('supplier_id', $supplier->id)
            ->where('type', InvoiceType::Purchase)
            ->whereIn('status', [
                InvoiceStatus::Confirmed,
                InvoiceStatus::PartiallyPaid,
                InvoiceStatus::Paid,
                InvoiceStatus::Reversed,
            ])
            ->with([
                'paymentAllocations.payment',
                'nettingLines.batch',
                'childInvoices',
                'supplierRefunds',
                'voidRecord',
            ])
            ->orderBy('id')
            ->get();
        $total = '0.00';

        foreach ($invoices as $invoice) {
            $outstanding = $this->outstandingFromLoadedRelations($invoice);

            $total = Decimal::add($total, $outstanding, Decimal::MONEY_SCALE);
        }

        return $total;
    }

    public function outstandingForInvoice(
        Invoice $invoice,
        bool $lockForUpdate = false,
    ): string {
        if ($this->isVoided($invoice)) {
            return '0.00';
        }

        if ($lockForUpdate) {
            $paid = '0.00';

            foreach (PaymentAllocation::query()
                ->join('payments', 'payments.id', '=', 'payment_allocations.payment_id')
                ->where('payment_allocations.invoice_id', $invoice->id)
                ->where('payments.status', 'confirmed')
                ->orderBy('payment_allocations.id')
                ->lockForUpdate()
                ->get(['payment_allocations.amount']) as $allocation) {
                $paid = Decimal::add($paid, $allocation->amount, Decimal::MONEY_SCALE);
            }

            $returned = '0.00';

            foreach (Invoice::query()
                ->where('parent_invoice_id', $invoice->id)
                ->where('type', InvoiceType::PurchaseReturn)
                ->where('status', InvoiceStatus::Confirmed)
                ->orderBy('id')
                ->lockForUpdate()
                ->get(['total']) as $return) {
                $returned = Decimal::add($returned, $return->total, Decimal::MONEY_SCALE);
            }

            $netted = '0.00';

            foreach (TreasuryNettingLine::query()
                ->join('treasury_netting_batches', 'treasury_netting_batches.id', '=', 'treasury_netting_lines.batch_id')
                ->where('treasury_netting_lines.invoice_id', $invoice->id)
                ->where('treasury_netting_lines.side', 'payable')
                ->where('treasury_netting_batches.status', 'posted')
                ->orderBy('treasury_netting_lines.id')
                ->lockForUpdate()
                ->get(['treasury_netting_lines.amount']) as $netting) {
                $netted = Decimal::add($netted, $netting->amount, Decimal::MONEY_SCALE);
            }

            $remaining = Decimal::subtract($invoice->total, $paid, Decimal::MONEY_SCALE);
            $remaining = Decimal::subtract($remaining, $returned, Decimal::MONEY_SCALE);
            $remaining = Decimal::subtract($remaining, $netted, Decimal::MONEY_SCALE);
            $refunded = (string) ReturnRefund::query()
                ->where('original_invoice_id', $invoice->id)
                ->where('direction', 'supplier')
                ->where('status', 'posted')
                ->lockForUpdate()
                ->sum('amount');
            $remaining = Decimal::add($remaining, $refunded, Decimal::MONEY_SCALE);

            return $remaining;
        }

        $invoice->load([
            'paymentAllocations.payment',
            'nettingLines.batch',
            'childInvoices',
            'supplierRefunds',
            'voidRecord',
        ]);

        return $this->outstandingFromLoadedRelations($invoice);
    }

    public function storeOutstanding(int $storeId, ?int $branchId = null): string
    {
        $invoices = Invoice::query()
            ->where('store_id', $storeId)
            ->when($branchId !== null, fn ($query) => $query->where('branch_id', $branchId))
            ->where('type', InvoiceType::Purchase)
            ->whereIn('status', [
                InvoiceStatus::Confirmed,
                InvoiceStatus::PartiallyPaid,
                InvoiceStatus::Paid,
                InvoiceStatus::Reversed,
            ])
            ->with([
                'paymentAllocations.payment',
                'nettingLines.batch',
                'childInvoices',
                'supplierRefunds',
                'voidRecord',
            ])
            ->get();
        $total = '0.00';

        foreach ($invoices as $invoice) {
            $outstanding = $this->outstandingFromLoadedRelations($invoice);

            $total = Decimal::add($total, $outstanding, Decimal::MONEY_SCALE);
        }

        return $total;
    }

    /**
     * @return Collection<int, Invoice>
     */
    public function openInvoices(
        Supplier $supplier,
        int $storeId,
        ?int $focusInvoiceId = null,
        ?int $branchId = null,
    ): Collection {
        return Invoice::query()
            ->where('store_id', $storeId)
            ->when($branchId !== null, fn ($query) => $query->where('branch_id', $branchId))
            ->where('supplier_id', $supplier->id)
            ->where('type', InvoiceType::Purchase)
            ->whereIn('status', [
                InvoiceStatus::Confirmed,
                InvoiceStatus::PartiallyPaid,
                InvoiceStatus::Paid,
                InvoiceStatus::Reversed,
            ])
            ->with([
                'paymentAllocations.payment',
                'nettingLines.batch',
                'childInvoices',
                'supplierRefunds',
                'voidRecord',
            ])
            ->when($focusInvoiceId !== null, function ($query) use ($focusInvoiceId): void {
                $query->orderByRaw('CASE WHEN id = ? THEN 0 ELSE 1 END', [$focusInvoiceId]);
            })
            ->orderBy('invoice_date')
            ->orderBy('id')
            ->get()
            ->filter(fn (Invoice $invoice): bool => Decimal::isPositive(
                $this->outstandingFromLoadedRelations($invoice),
            ))
            ->values();
    }

    private function isVoided(Invoice $invoice): bool
    {
        if ($invoice->status !== InvoiceStatus::Reversed) {
            return false;
        }

        return $invoice->relationLoaded('voidRecord')
            ? $invoice->voidRecord !== null
            : $invoice->voidRecord()->exists();
    }

    private function outstandingFromLoadedRelations(Invoice $invoice): string
    {
        if ($this->isVoided($invoice)) {
            return '0.00';
        }

        $paid = '0.00';

        foreach ($invoice->paymentAllocations as $allocation) {
            if ($allocation->payment?->status === TreasuryDocumentStatus::Confirmed) {
                $paid = Decimal::add($paid, $allocation->amount, Decimal::MONEY_SCALE);
            }
        }

        $returned = '0.00';

        foreach ($invoice->childInvoices as $return) {
            if ($return->type === InvoiceType::PurchaseReturn
                && $return->status === InvoiceStatus::Confirmed) {
                $returned = Decimal::add($returned, $return->total, Decimal::MONEY_SCALE);
            }
        }

        $netted = '0.00';

        foreach ($invoice->nettingLines as $netting) {
            if ($netting->side === 'payable' && $netting->batch?->status === 'posted') {
                $netted = Decimal::add($netted, $netting->amount, Decimal::MONEY_SCALE);
            }
        }

        $remaining = Decimal::subtract($invoice->total, $paid, Decimal::MONEY_SCALE);
        $remaining = Decimal::subtract($remaining, $returned, Decimal::MONEY_SCALE);
        $remaining = Decimal::subtract($remaining, $netted, Decimal::MONEY_SCALE);
        $refunded = '0.00';

        foreach ($invoice->supplierRefunds as $refund) {
            if ($refund->status === 'posted') {
                $refunded = Decimal::add($refunded, $refund->amount, Decimal::MONEY_SCALE);
            }
        }

        return Decimal::add($remaining, $refunded, Decimal::MONEY_SCALE);
    }
}
