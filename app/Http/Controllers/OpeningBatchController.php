<?php

namespace App\Http\Controllers;

use App\Enums\AccountLevel;
use App\Enums\AccountType;
use App\Enums\BranchOpeningStatus;
use App\Models\Account;
use App\Models\Branch;
use App\Models\FiscalYear;
use App\Models\OpeningBatch;
use App\Models\Party;
use App\Models\Product;
use App\Models\Store;
use App\Models\TreasuryAccount;
use App\Services\Accounting\OpeningBatchService;
use App\Services\Branches\BranchContextService;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class OpeningBatchController extends Controller
{
    public function index(
        Request $request,
        OpeningBatchService $service,
    ): Response {
        abort_unless($request->user()?->canManageStoreSettings(), 403);

        $store = Store::query()->where('code', 'MAIN')->firstOrFail();
        $branch = $this->resolveBranch($request, $store);
        $fiscalYear = $this->currentFiscalYear($store);

        $batches = OpeningBatch::query()
            ->where('store_id', $store->id)
            ->where('branch_id', $branch->id)
            ->with('journalEntry:id,entry_number')
            ->withCount('lines')
            ->latest('id')
            ->limit(20)
            ->get();

        return Inertia::render('opening-batches/Index', [
            'branch' => ['id' => $branch->id, 'name' => $branch->name],
            'branches' => Branch::query()
                ->where('store_id', $store->id)
                ->where('is_active', true)
                ->orderByDesc('is_default')
                ->orderBy('name')
                ->get(['id', 'code', 'name'])
                ->map(fn (Branch $item): array => [
                    'id' => (int) $item->id,
                    'code' => $item->code,
                    'name' => $item->name,
                ]),
            'default_scope' => $branch->opening_status === BranchOpeningStatus::Pending
                ? 'branch_inception'
                : 'fiscal_year',
            'fiscal_year' => [
                'id' => $fiscalYear->id,
                'title' => $fiscalYear->title,
                'starts_on' => $fiscalYear->starts_on->toDateString(),
                'ends_on' => $fiscalYear->ends_on->toDateString(),
            ],
            'default_date' => $branch->activated_on?->toDateString()
                ?? $fiscalYear->starts_on->toDateString(),
            'submission_token' => (string) Str::uuid(),
            'accounts' => Account::query()
                ->where('store_id', $store->id)
                ->where('level', AccountLevel::Subsidiary)
                ->whereIn('type', [AccountType::Asset, AccountType::Liability, AccountType::Equity])
                ->where('is_active', true)
                ->orderBy('code')
                ->get(['id', 'code', 'name', 'type'])
                ->map(fn (Account $account): array => [
                    'id' => $account->id,
                    'code' => $account->code,
                    'name' => $account->name,
                    'type' => $account->type->value,
                ]),
            'parties' => Party::query()
                ->where('store_id', $store->id)
                ->where('is_active', true)
                ->orderBy('name')
                ->get(['id', 'code', 'name']),
            'treasury_accounts' => TreasuryAccount::query()
                ->where('store_id', $store->id)
                ->where('branch_id', $branch->id)
                ->where('is_active', true)
                ->orderBy('code')
                ->get(['id', 'code', 'name', 'type']),
            'warehouses' => $branch->warehouses()
                ->where('is_active', true)
                ->orderByDesc('is_default')
                ->get(['id', 'name']),
            'products' => Product::query()
                ->where('is_active', true)
                ->where('item_type', 'stock')
                ->where('track_batches', false)
                ->where('track_serials', false)
                ->whereDoesntHave('variants')
                ->orderBy('name')
                ->get(['id', 'code', 'name', 'unit', 'purchase_price']),
            'batches' => $batches->map(fn (OpeningBatch $batch): array => [
                'id' => $batch->id,
                'date' => $batch->opening_date->toDateString(),
                'scope' => $batch->opening_scope,
                'status' => $batch->status,
                'lines_count' => $batch->lines_count,
                'entry_number' => $batch->journalEntry?->entry_number,
                'total' => (string) $batch->lines()->sum('debit'),
                'reconciliation' => $service->reconciliation($batch),
            ]),
        ]);
    }

    public function store(
        Request $request,
        OpeningBatchService $service,
    ): RedirectResponse {
        abort_unless($request->user()?->canManageStoreSettings(), 403);

        $validated = $request->validate([
            'submission_token' => ['required', 'uuid'],
            'branch_id' => ['nullable', 'integer'],
            'opening_date' => ['required', 'date'],
            'opening_scope' => ['nullable', 'in:fiscal_year,branch_inception,warehouse_inception'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'lines' => ['required', 'array', 'min:1', 'max:100'],
            'lines.*.type' => ['required', 'in:gl,party,treasury,inventory'],
            'lines.*.account_id' => ['nullable', 'integer'],
            'lines.*.party_id' => ['nullable', 'integer'],
            'lines.*.treasury_account_id' => ['nullable', 'integer'],
            'lines.*.warehouse_id' => ['nullable', 'integer'],
            'lines.*.product_id' => ['nullable', 'integer'],
            'lines.*.quantity' => ['nullable', 'numeric', 'min:0'],
            'lines.*.unit_cost' => ['nullable', 'numeric', 'min:0'],
            'lines.*.debit' => ['nullable', 'numeric', 'min:0'],
            'lines.*.credit' => ['nullable', 'numeric', 'min:0'],
            'lines.*.description' => ['nullable', 'string', 'max:500'],
        ]);

        $store = Store::query()->where('code', 'MAIN')->firstOrFail();
        $branch = $this->resolveBranch($request, $store);
        $fiscalYear = $this->currentFiscalYear($store);
        $scope = (string) ($validated['opening_scope'] ?? 'fiscal_year');

        if ($branch->opening_status === BranchOpeningStatus::Pending
            && $scope !== 'branch_inception') {
            throw ValidationException::withMessages([
                'opening' => 'برای شعبهٔ جدید ابتدا افتتاحیهٔ تأسیس شعبه را ثبت کنید.',
            ]);
        }

        try {
            $batch = $service->post(
                $store,
                $branch,
                $fiscalYear,
                (string) $validated['opening_date'],
                $validated['lines'],
                $request->user(),
                (string) $validated['submission_token'],
                $validated['notes'] ?? null,
                $scope,
            );
        } catch (DomainException $exception) {
            throw ValidationException::withMessages(['opening' => $exception->getMessage()]);
        }

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => "افتتاحیهٔ واحد {$batch->journalEntry?->entry_number} ثبت شد.",
        ]);

        return to_route(
            'opening-batches.index',
            $branch->is_default ? [] : ['branch_id' => $branch->id],
        );
    }

    public function reverse(
        Request $request,
        OpeningBatch $openingBatch,
        OpeningBatchService $service,
    ): RedirectResponse {
        abort_unless($request->user()?->canManageStoreSettings(), 403);

        $store = Store::query()->where('code', 'MAIN')->firstOrFail();
        abort_unless((int) $openingBatch->store_id === (int) $store->id, 404);

        try {
            $service->reverse($openingBatch, $request->user());
        } catch (DomainException $exception) {
            throw ValidationException::withMessages(['opening' => $exception->getMessage()]);
        }

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => 'افتتاحیهٔ واحد ابطال شد.',
        ]);

        $branch = Branch::query()->whereKey($openingBatch->branch_id)->first();

        return to_route(
            'opening-batches.index',
            $branch?->is_default === false ? ['branch_id' => $openingBatch->branch_id] : [],
        );
    }

    private function resolveBranch(Request $request, Store $store): Branch
    {
        $branchId = $request->integer('branch_id') ?: null;

        if ($branchId !== null) {
            return Branch::query()
                ->where('store_id', $store->id)
                ->findOrFail($branchId);
        }

        return app(BranchContextService::class)->active($request->user(), $store);
    }

    private function currentFiscalYear(Store $store): FiscalYear
    {
        return FiscalYear::query()
            ->where('store_id', $store->id)
            ->where('is_current', true)
            ->where('status', 'open')
            ->firstOrFail();
    }
}
