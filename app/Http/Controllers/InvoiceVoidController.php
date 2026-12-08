<?php

namespace App\Http\Controllers;

use App\Enums\InvoiceType;
use App\Http\Requests\InvoiceVoidRequest;
use App\Models\Invoice;
use App\Models\Store;
use App\Services\Accounting\InvoiceVoidService;
use App\Services\Branches\BranchContextService;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class InvoiceVoidController extends Controller
{
    public function store(
        InvoiceVoidRequest $request,
        Invoice $invoice,
        InvoiceVoidService $voids,
        BranchContextService $branches,
    ): RedirectResponse {
        $store = $this->mainStore();
        $branch = $branches->active($request->user(), $store);
        abort_unless(
            (int) $invoice->store_id === (int) $store->id
            && (int) $invoice->branch_id === (int) $branch->id,
            404,
        );

        try {
            $voids->void(
                $invoice,
                $request->validated('reason'),
                $request->user(),
                (string) Str::uuid(),
            );
        } catch (DomainException $exception) {
            throw ValidationException::withMessages(['void' => $exception->getMessage()]);
        }

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => "فاکتور {$invoice->invoice_number} ابطال شد.",
        ]);

        return to_route(
            $invoice->type === InvoiceType::Sales ? 'sales.show' : 'purchases.show',
            $invoice,
        );
    }

    private function mainStore(): Store
    {
        return Store::query()->where('code', 'MAIN')->firstOrFail();
    }
}
