<?php

namespace App\Http\Controllers;

use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Http\Requests\StoreQuotationRequest;
use App\Http\Requests\UpdateQuotationRequest;
use App\Models\Branch;
use App\Models\FiscalYear;
use App\Models\InventoryReservation;
use App\Models\Invoice;
use App\Models\Store;
use App\Services\Branches\BranchContextService;
use App\Services\Invoices\InvoiceDeletionService;
use App\Services\Sales\SalesFormDataService;
use App\Services\Sales\SalesService;
use App\Support\Digits;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class QuotationController extends Controller
{
    public function index(Request $request): Response
    {
        abort_unless($request->user()?->canManageSales(), 403);

        $store = $this->mainStore();
        $branch = $this->defaultBranch($store);
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::enum(InvoiceStatus::class)],
        ]);
        $search = trim(Digits::toLatin((string) ($validated['search'] ?? '')));
        $status = $validated['status'] ?? null;
        $base = Invoice::query()
            ->where('store_id', $store->id)
            ->where('branch_id', $branch->id)
            ->where('type', InvoiceType::Quotation);
        $quotations = (clone $base)
            ->with(['customer.party', 'warehouse', 'convertedInvoices'])
            ->when($search !== '', function (Builder $query) use ($search): void {
                $term = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search).'%';
                $query->where(function (Builder $query) use ($term): void {
                    $query
                        ->where('invoice_number', 'like', $term)
                        ->orWhereHas('customer.party', function (Builder $query) use ($term): void {
                            $query
                                ->where('name', 'like', $term)
                                ->orWhere('code', 'like', $term)
                                ->orWhere('phone', 'like', $term);
                        });
                });
            })
            ->when($status !== null, fn (Builder $query) => $query->where('status', $status))
            ->orderByDesc('invoice_date')
            ->orderByDesc('id')
            ->paginate(15)
            ->withQueryString()
            ->through(function (Invoice $quotation): array {
                $party = $quotation->partyIdentity();
                $converted = $quotation->convertedInvoices->first();

                return [
                    'id' => $quotation->id,
                    'invoice_number' => $quotation->invoice_number,
                    'invoice_date' => $quotation->invoice_date->toDateString(),
                    'due_date' => $quotation->due_date?->toDateString(),
                    'status' => $quotation->status->value,
                    'total' => $quotation->total,
                    'warehouse' => $quotation->warehouse?->name,
                    'converted_invoice' => $converted === null ? null : [
                        'id' => $converted->id,
                        'invoice_number' => $converted->invoice_number,
                    ],
                    'customer' => [
                        'name' => $party['name'],
                        'code' => $party['code'],
                        'phone' => $party['phone'],
                    ],
                ];
            });

        return Inertia::render('quotations/Index', [
            'quotations' => $quotations,
            'filters' => [
                'search' => $search,
                'status' => $status,
            ],
            'summary' => [
                'total' => (clone $base)->count(),
                'draft' => (clone $base)->where('status', InvoiceStatus::Draft)->count(),
                'converted' => (clone $base)->whereHas('convertedInvoices')->count(),
            ],
        ]);
    }

    public function create(Request $request, SalesFormDataService $forms): Response
    {
        abort_unless($request->user()?->canManageSales(), 403);

        return Inertia::render('sales/Create', $forms->build(null, InvoiceType::Quotation));
    }

    public function store(StoreQuotationRequest $request, SalesService $sales): RedirectResponse
    {
        $store = $this->mainStore();
        $branch = $this->defaultBranch($store);
        $fiscalYear = $this->currentFiscalYear($store);
        $data = $request->validated();

        try {
            $quotation = $sales->createDraft(
                [
                    'store_id' => $store->id,
                    'branch_id' => $branch->id,
                    'fiscal_year_id' => $fiscalYear->id,
                    'customer_id' => (int) $data['customer_id'],
                    'invoice_date' => $data['invoice_date'],
                    'due_date' => $data['due_date'] ?? null,
                    'notes' => $data['notes'] ?? null,
                    'currency_id' => $data['currency_id'] ?? null,
                    'exchange_rate_snapshot' => $data['exchange_rate'] ?? 1,
                    'cost_center_dimension_value_id' => $data['cost_center_id'] ?? null,
                    'profit_center_dimension_value_id' => $data['profit_center_id'] ?? null,
                    'warehouse_id' => (int) $data['warehouse_id'],
                    'created_by' => $request->user()->id,
                ],
                $data['items'],
                $data['submission_token'],
                false,
                InvoiceType::Quotation,
            );
        } catch (DomainException $exception) {
            throw ValidationException::withMessages([
                'quotation' => $exception->getMessage(),
            ]);
        }

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => "پیش‌فاکتور {$quotation->invoice_number} ایجاد و موجودی آن رزرو شد.",
        ]);

        return to_route('quotations.show', $quotation);
    }

    public function edit(
        Request $request,
        Invoice $quotation,
        SalesFormDataService $forms,
    ): Response {
        abort_unless($request->user()?->canManageSales(), 403);
        $this->assertDraftQuotation($quotation);

        return Inertia::render('sales/Create', $forms->build($quotation, InvoiceType::Quotation));
    }

    public function update(
        UpdateQuotationRequest $request,
        Invoice $quotation,
        SalesService $sales,
    ): RedirectResponse {
        $this->assertDraftQuotation($quotation);
        $data = $request->validated();

        try {
            $updated = $sales->updateDraft(
                $quotation,
                [
                    'store_id' => $quotation->store_id,
                    'branch_id' => $quotation->branch_id,
                    'fiscal_year_id' => $quotation->fiscal_year_id,
                    'customer_id' => (int) $data['customer_id'],
                    'invoice_date' => $data['invoice_date'],
                    'due_date' => $data['due_date'] ?? null,
                    'notes' => $data['notes'] ?? null,
                    'currency_id' => $data['currency_id'] ?? null,
                    'exchange_rate_snapshot' => $data['exchange_rate'] ?? 1,
                    'cost_center_dimension_value_id' => $data['cost_center_id'] ?? null,
                    'profit_center_dimension_value_id' => $data['profit_center_id'] ?? null,
                    'warehouse_id' => (int) $data['warehouse_id'],
                    'created_by' => $quotation->created_by,
                ],
                $data['items'],
            );
        } catch (DomainException $exception) {
            throw ValidationException::withMessages([
                'quotation' => $exception->getMessage(),
            ]);
        }

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => "پیش‌فاکتور {$updated->invoice_number} ذخیره و رزرو آن به‌روزرسانی شد.",
        ]);

        return to_route('quotations.show', $updated);
    }

    public function show(Request $request, Invoice $quotation): Response
    {
        abort_unless($request->user()?->canManageSales(), 403);
        $this->assertQuotation($quotation);
        $quotation->load(['customer.party', 'items', 'warehouse', 'convertedInvoices']);
        $party = $quotation->partyIdentity();
        $converted = $quotation->convertedInvoices->first();
        $reservations = InventoryReservation::query()
            ->where('source_type', $quotation->getMorphClass())
            ->where('source_id', $quotation->id)
            ->with('product:id,code,name')
            ->orderBy('id')
            ->get()
            ->map(fn (InventoryReservation $reservation): array => [
                'id' => $reservation->id,
                'product_code' => $reservation->product?->code,
                'product_name' => $reservation->product?->name,
                'quantity' => $reservation->quantity,
                'status' => $reservation->status->value,
                'expires_at' => $reservation->expires_at?->toIso8601String(),
            ])
            ->values()
            ->all();

        return Inertia::render('quotations/Show', [
            'quotation' => [
                'id' => $quotation->id,
                'invoice_number' => $quotation->invoice_number,
                'invoice_date' => $quotation->invoice_date->toDateString(),
                'due_date' => $quotation->due_date?->toDateString(),
                'notes' => $quotation->notes,
                'status' => $quotation->status->value,
                'subtotal' => $quotation->subtotal,
                'discount_total' => $quotation->discount_total,
                'tax_total' => $quotation->tax_total,
                'total' => $quotation->total,
                'warehouse' => $quotation->warehouse?->name,
                'customer' => [
                    'name' => $party['name'],
                    'code' => $party['code'],
                    'phone' => $party['phone'],
                ],
                'items' => $quotation->items->map(fn ($item): array => [
                    'id' => $item->id,
                    'product_code' => $item->product_code,
                    'product_name' => $item->product_name,
                    'unit' => $item->unit,
                    'quantity' => $item->quantity,
                    'unit_price' => $item->unit_price,
                    'discount_amount' => $item->discount_amount,
                    'tax_rate' => $item->tax_rate,
                    'tax_amount' => $item->tax_amount,
                    'line_total' => $item->line_total,
                ])->values()->all(),
            ],
            'reservations' => $reservations,
            'converted_invoice' => $converted === null ? null : [
                'id' => $converted->id,
                'invoice_number' => $converted->invoice_number,
                'status' => $converted->status->value,
            ],
            'can_edit' => $quotation->status === InvoiceStatus::Draft && $converted === null,
            'can_convert' => $quotation->status === InvoiceStatus::Draft && $converted === null,
            'can_cancel' => $quotation->status === InvoiceStatus::Draft && $converted === null,
            'can_delete' => $quotation->status === InvoiceStatus::Draft && $converted === null,
        ]);
    }

    public function convert(
        Request $request,
        Invoice $quotation,
        SalesService $sales,
    ): RedirectResponse {
        abort_unless($request->user()?->canManageSales(), 403);
        $this->assertQuotation($quotation);

        try {
            $invoice = $sales->convertQuotation($quotation, $request->user());
        } catch (DomainException $exception) {
            throw ValidationException::withMessages([
                'quotation' => $exception->getMessage(),
            ]);
        }

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => "پیش‌فاکتور {$quotation->invoice_number} به پیش‌نویس فاکتور {$invoice->invoice_number} تبدیل شد.",
        ]);

        return to_route('sales.show', $invoice);
    }

    public function cancel(
        Request $request,
        Invoice $quotation,
        SalesService $sales,
    ): RedirectResponse {
        abort_unless($request->user()?->canManageSales(), 403);
        $this->assertQuotation($quotation);

        try {
            $sales->cancelQuotation($quotation, $request->user());
        } catch (DomainException $exception) {
            throw ValidationException::withMessages([
                'quotation' => $exception->getMessage(),
            ]);
        }

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => "پیش‌فاکتور {$quotation->invoice_number} لغو و رزرو آن آزاد شد.",
        ]);

        return to_route('quotations.show', $quotation);
    }

    public function destroy(
        Request $request,
        Invoice $quotation,
        InvoiceDeletionService $deletions,
    ): RedirectResponse {
        abort_unless($request->user()?->canManageSales(), 403);
        $this->assertQuotation($quotation);
        $store = $this->mainStore();
        $branch = $this->defaultBranch($store);

        try {
            $deletions->deleteDraft($quotation, InvoiceType::Quotation, $store->id, $branch->id);
        } catch (DomainException $exception) {
            throw ValidationException::withMessages([
                'quotation' => $exception->getMessage(),
            ]);
        }

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => "پیش‌فاکتور {$quotation->invoice_number} حذف و رزرو آن آزاد شد.",
        ]);

        return to_route('quotations.index');
    }

    private function assertQuotation(Invoice $quotation): void
    {
        abort_unless(
            $quotation->type === InvoiceType::Quotation
            && $quotation->store_id === $this->mainStore()->id
            && $quotation->branch_id === $this->defaultBranch($this->mainStore())->id,
            404,
        );
    }

    private function assertDraftQuotation(Invoice $quotation): void
    {
        $this->assertQuotation($quotation);
        abort_unless(
            $quotation->status === InvoiceStatus::Draft
            && ! $quotation->convertedInvoices()->exists(),
            404,
        );
    }

    private function mainStore(): Store
    {
        return Store::query()->where('code', 'MAIN')->firstOrFail();
    }

    private function defaultBranch(Store $store): Branch
    {
        return app(BranchContextService::class)->active(request()->user(), $store);
    }

    private function currentFiscalYear(Store $store): FiscalYear
    {
        return $store->fiscalYears()
            ->where('is_current', true)
            ->firstOrFail();
    }
}
