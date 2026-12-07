<?php

namespace App\Http\Controllers;

use App\Http\Requests\TreasuryNettingRequest;
use App\Models\Customer;
use App\Models\FiscalYear;
use App\Models\Party;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\TreasuryNettingBatch;
use App\Services\Accounting\NettingService;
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

class TreasuryNettingController extends Controller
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

        $parties = Party::query()
            ->where('store_id', $store->id)
            ->whereHas('customer')
            ->whereHas('supplier')
            ->orderBy('name')
            ->get(['id', 'code', 'name'])
            ->map(fn (Party $party): array => [
                'id' => $party->id,
                'code' => $party->code,
                'name' => $party->name,
            ])
            ->values();

        $batches = TreasuryNettingBatch::query()
            ->with(['party:id,code,name', 'lines.invoice:id,invoice_number'])
            ->where('store_id', $store->id)
            ->where('branch_id', $branch->id)
            ->orderByDesc('netting_date')
            ->orderByDesc('id')
            ->limit(30)
            ->get()
            ->map(fn (TreasuryNettingBatch $batch): array => [
                'id' => $batch->id,
                'netting_date' => $batch->netting_date->toDateString(),
                'party_name' => $batch->party?->name,
                'amount' => $batch->amount,
                'lines_count' => $batch->lines->count(),
                'invoice_numbers' => $batch->lines
                    ->pluck('invoice.invoice_number')
                    ->filter()
                    ->unique()
                    ->values()
                    ->all(),
            ]);

        return Inertia::render('treasury/Nettings', [
            'defaults' => [
                'netting_date' => $date,
                'submission_token' => (string) Str::uuid(),
            ],
            'fiscal_year' => [
                'title' => $fiscalYear->title,
                'starts_on' => $fiscalYear->starts_on->toDateString(),
                'ends_on' => $fiscalYear->ends_on->toDateString(),
            ],
            'branch' => ['id' => $branch->id, 'name' => $branch->name],
            'parties' => $parties,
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
            'party_id' => ['required', 'integer', 'exists:parties,id'],
        ]);
        $store = $this->mainStore();
        $branch = $branches->active($request->user(), $store);
        $party = Party::query()
            ->whereKey((int) $validated['party_id'])
            ->where('store_id', $store->id)
            ->firstOrFail();
        $customer = Customer::query()->where('party_id', $party->id)->firstOrFail();
        $supplier = Supplier::query()->where('party_id', $party->id)->firstOrFail();

        $receivableInvoices = $receivables->openInvoices($customer, $store->id, null, $branch->id)
            ->map(fn ($invoice): array => [
                'id' => $invoice->id,
                'number' => $invoice->invoice_number,
                'date' => $invoice->invoice_date->toDateString(),
                'total' => $invoice->total,
                'outstanding' => $receivables->outstandingForInvoice($invoice),
            ])->values();
        $payableInvoices = $payables->openInvoices($supplier, $store->id, null, $branch->id)
            ->map(fn ($invoice): array => [
                'id' => $invoice->id,
                'number' => $invoice->invoice_number,
                'date' => $invoice->invoice_date->toDateString(),
                'total' => $invoice->total,
                'outstanding' => $payables->outstandingForInvoice($invoice),
            ])->values();

        return response()->json([
            'receivables' => $receivableInvoices,
            'payables' => $payableInvoices,
        ]);
    }

    public function store(
        TreasuryNettingRequest $request,
        NettingService $netting,
        BranchContextService $branches,
    ): RedirectResponse {
        $store = $this->mainStore();
        $branch = $branches->active($request->user(), $store);
        $fiscalYear = $this->currentFiscalYear($store);
        $data = $request->validated();

        try {
            $netting->allocate(
                $store,
                $branch,
                $fiscalYear,
                (int) $data['party_id'],
                $data['netting_date'],
                $data['lines'],
                $request->user(),
                $data['submission_token'],
            );
        } catch (DomainException $exception) {
            throw ValidationException::withMessages(['netting' => $exception->getMessage()]);
        }

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => 'تهاتر حساب‌ها ثبت شد.',
        ]);

        return to_route('treasury-nettings.index');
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
