<?php

namespace App\Http\Controllers;

use App\Http\Requests\TreasuryAllocationRequest;
use App\Models\Customer;
use App\Models\FiscalYear;
use App\Models\Payment;
use App\Models\Receipt;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\TreasuryAllocationBatch;
use App\Services\Accounting\AdvanceAllocationService;
use App\Services\Branches\BranchContextService;
use App\Services\Purchasing\SupplierPayableService;
use App\Services\Sales\CustomerReceivableService;
use App\Support\BusinessClock;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class TreasuryAllocationController extends Controller
{
    public function index(
        Request $request,
        BranchContextService $branches,
        BusinessClock $clock,
    ): Response {
        abort_unless($request->user()?->canManageTreasury(), 403);

        $store = $this->mainStore();
        $branch = $branches->active($request->user(), $store);
        $fiscalYear = $this->currentFiscalYear($store);
        $date = max(
            $fiscalYear->starts_on->toDateString(),
            min($fiscalYear->ends_on->toDateString(), $clock->today($store)->toDateString()),
        );

        $customers = Customer::query()
            ->with('party:id,code,name,store_id,is_active')
            ->whereHas('party', fn ($query) => $query->where('store_id', $store->id))
            ->get()
            ->filter(fn (Customer $customer): bool => $customer->party !== null)
            ->map(fn (Customer $customer): array => [
                'party_id' => $customer->party_id,
                'code' => $customer->party->code,
                'name' => $customer->party->name,
            ])
            ->values();

        $suppliers = Supplier::query()
            ->with('party:id,code,name,store_id,is_active')
            ->whereHas('party', fn ($query) => $query->where('store_id', $store->id))
            ->get()
            ->filter(fn (Supplier $supplier): bool => $supplier->party !== null)
            ->map(fn (Supplier $supplier): array => [
                'party_id' => $supplier->party_id,
                'code' => $supplier->party->code,
                'name' => $supplier->party->name,
            ])
            ->values();

        $batches = TreasuryAllocationBatch::query()
            ->with(['party:id,code,name', 'lines.invoice:id,invoice_number'])
            ->where('store_id', $store->id)
            ->where('branch_id', $branch->id)
            ->orderByDesc('allocation_date')
            ->orderByDesc('id')
            ->limit(30)
            ->get()
            ->map(fn ($batch): array => [
                'id' => $batch->id,
                'allocation_date' => $batch->allocation_date->toDateString(),
                'direction' => $batch->direction,
                'party_name' => $batch->party?->name,
                'amount' => $batch->amount,
                'lines_count' => $batch->lines->count(),
                'document_numbers' => $batch->lines
                    ->pluck('invoice.invoice_number')
                    ->filter()
                    ->unique()
                    ->values()
                    ->all(),
            ]);

        return Inertia::render('treasury/Allocations', [
            'defaults' => [
                'allocation_date' => $date,
                'submission_token' => (string) Str::uuid(),
            ],
            'fiscal_year' => [
                'title' => $fiscalYear->title,
                'starts_on' => $fiscalYear->starts_on->toDateString(),
                'ends_on' => $fiscalYear->ends_on->toDateString(),
            ],
            'branch' => ['id' => $branch->id, 'name' => $branch->name],
            'customers' => $customers,
            'suppliers' => $suppliers,
            'batches' => $batches,
        ]);
    }

    public function options(
        Request $request,
        BranchContextService $branches,
        CustomerReceivableService $receivables,
        SupplierPayableService $payables,
    ): JsonResponse {
        abort_unless($request->user()?->canManageTreasury(), 403);

        $validated = $request->validate([
            'direction' => ['required', 'in:customer,supplier'],
            'party_id' => ['required', 'integer', 'exists:parties,id'],
        ]);
        $store = $this->mainStore();
        $branch = $branches->active($request->user(), $store);
        $partyId = (int) $validated['party_id'];

        if ($validated['direction'] === 'customer') {
            $customer = Customer::query()
                ->with('party')
                ->where('party_id', $partyId)
                ->whereHas('party', fn ($query) => $query->where('store_id', $store->id))
                ->firstOrFail();
            $advances = Receipt::query()
                ->where('store_id', $store->id)
                ->where('branch_id', $branch->id)
                ->where('customer_id', $customer->id)
                ->where('status', 'confirmed')
                ->with('allocations')
                ->orderBy('receipt_date')
                ->orderBy('id')
                ->get()
                ->filter(fn (Receipt $receipt): bool => (float) $receipt->unallocatedAmount() > 0)
                ->map(fn (Receipt $receipt): array => [
                    'id' => $receipt->id,
                    'number' => $receipt->receipt_number,
                    'date' => $receipt->receipt_date->toDateString(),
                    'amount' => $receipt->amount,
                    'unallocated' => $receipt->unallocatedAmount(),
                ])->values();
            $invoices = $receivables->openInvoices($customer, $store->id, null, $branch->id)
                ->map(fn ($invoice): array => [
                    'id' => $invoice->id,
                    'number' => $invoice->invoice_number,
                    'date' => $invoice->invoice_date->toDateString(),
                    'total' => $invoice->total,
                    'outstanding' => $receivables->outstandingForInvoice($invoice),
                ])->values();
        } else {
            $supplier = Supplier::query()
                ->with('party')
                ->where('party_id', $partyId)
                ->whereHas('party', fn ($query) => $query->where('store_id', $store->id))
                ->firstOrFail();
            $advances = Payment::query()
                ->where('store_id', $store->id)
                ->where('branch_id', $branch->id)
                ->where('supplier_id', $supplier->id)
                ->where('status', 'confirmed')
                ->with('allocations')
                ->orderBy('payment_date')
                ->orderBy('id')
                ->get()
                ->filter(fn (Payment $payment): bool => (float) $payment->unallocatedAmount() > 0)
                ->map(fn (Payment $payment): array => [
                    'id' => $payment->id,
                    'number' => $payment->payment_number,
                    'date' => $payment->payment_date->toDateString(),
                    'amount' => $payment->amount,
                    'unallocated' => $payment->unallocatedAmount(),
                ])->values();
            $invoices = $payables->openInvoices($supplier, $store->id, null, $branch->id)
                ->map(fn ($invoice): array => [
                    'id' => $invoice->id,
                    'number' => $invoice->invoice_number,
                    'date' => $invoice->invoice_date->toDateString(),
                    'total' => $invoice->total,
                    'outstanding' => $payables->outstandingForInvoice($invoice),
                ])->values();
        }

        return response()->json([
            'advances' => $advances,
            'invoices' => $invoices,
        ]);
    }

    public function store(
        TreasuryAllocationRequest $request,
        AdvanceAllocationService $allocations,
        BranchContextService $branches,
    ): RedirectResponse {
        $store = $this->mainStore();
        $branch = $branches->active($request->user(), $store);
        $fiscalYear = $this->currentFiscalYear($store);
        $data = $request->validated();

        try {
            $allocations->allocate(
                $store,
                $branch,
                $fiscalYear,
                $data['direction'],
                (int) $data['party_id'],
                $data['allocation_date'],
                $data['lines'],
                $request->user(),
                $data['submission_token'],
            );
        } catch (DomainException $exception) {
            throw ValidationException::withMessages(['allocation' => $exception->getMessage()]);
        }

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => 'تخصیص وجه ثبت شد.',
        ]);

        return to_route('treasury-allocations.index');
    }

    private function mainStore(): Store
    {
        return Store::query()->where('code', 'MAIN')->firstOrFail();
    }

    private function currentFiscalYear(Store $store): FiscalYear
    {
        return FiscalYear::query()
            ->where('store_id', $store->id)
            ->where('is_current', true)
            ->firstOrFail();
    }
}
