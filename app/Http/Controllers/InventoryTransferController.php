<?php

namespace App\Http\Controllers;

use App\Http\Requests\InventoryTransferRequest;
use App\Models\Branch;
use App\Models\InventoryTransfer;
use App\Models\Store;
use App\Models\Warehouse;
use App\Services\Branches\BranchContextService;
use App\Services\Inventory\InventoryTransferService;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class InventoryTransferController extends Controller
{
    public function index(Request $request, InventoryTransferService $transfers): Response
    {
        abort_unless($request->user()?->canTransferInventory(), 403);
        $store = $this->mainStore();
        $branch = app(BranchContextService::class)->active($request->user(), $store);
        $validated = $request->validate([
            'warehouse_id' => [
                'nullable',
                'integer',
                Rule::exists('warehouses', 'id')
                    ->where('store_id', $store->id)
                    ->where('branch_id', $branch->id),
            ],
            'status' => ['nullable', Rule::in([
                'in_transit',
                'open_transit',
                'partially_received',
                'received',
                'discrepancy',
                'reversed',
                'posted',
            ])],
            'branch_scope' => ['nullable', Rule::in(['active', 'all'])],
        ]);
        $branchScope = ($validated['branch_scope'] ?? 'active') === 'all' ? 'all' : 'active';

        if ($branchScope === 'all' && ! $request->user()->canManageBranches()) {
            abort(403, 'گزارش تجمیعی انتقال‌ها فقط برای مدیر مجاز است.');
        }

        $filters = [
            'warehouse_id' => isset($validated['warehouse_id'])
                ? (int) $validated['warehouse_id']
                : null,
            'status' => $validated['status'] ?? null,
            'branch_scope' => $branchScope,
        ];
        $branchId = $branchScope === 'all' ? null : $branch->id;

        return Inertia::render('inventory/transfers/Index', [
            'transfers' => $transfers->paginate(
                $store,
                $filters,
                $branchId,
                $request->user()->canViewInventoryCosts(),
            ),
            'filters' => $filters,
            'warehouses' => $this->warehouses($store),
            'can_view_costs' => $request->user()->canViewInventoryCosts(),
            'can_aggregate_branches' => $request->user()->canManageBranches(),
            'active_branch_id' => $branch->id,
        ]);
    }

    public function create(
        Request $request,
        BranchContextService $branches,
    ): Response {
        abort_unless($request->user()?->canTransferInventory(), 403);
        $store = $this->mainStore();
        $sourceBranch = $branches->active($request->user(), $store);
        $allowedBranches = $branches->allowedBranches($request->user(), $store);
        $warehouses = Warehouse::query()
            ->where('store_id', $store->id)
            ->whereIn('branch_id', $allowedBranches->pluck('id'))
            ->where('is_active', true)
            ->orderByDesc('is_default')
            ->orderBy('name')
            ->get(['id', 'branch_id', 'code', 'name', 'is_default']);

        return Inertia::render('inventory/transfers/Create', [
            'source_branch_id' => $sourceBranch->id,
            'source_warehouses' => $warehouses
                ->where('branch_id', $sourceBranch->id)
                ->values()
                ->map(fn (Warehouse $warehouse): array => [
                    'id' => $warehouse->id,
                    'code' => $warehouse->code,
                    'name' => $warehouse->name,
                    'is_default' => $warehouse->is_default,
                ])
                ->all(),
            'branches' => $allowedBranches->map(fn ($branch): array => [
                'id' => $branch->id,
                'code' => $branch->code,
                'name' => $branch->name,
            ])->values()->all(),
            'warehouses' => $warehouses->map(fn (Warehouse $warehouse): array => [
                'id' => $warehouse->id,
                'branch_id' => $warehouse->branch_id,
                'code' => $warehouse->code,
                'name' => $warehouse->name,
                'is_default' => $warehouse->is_default,
            ])->values()->all(),
            'can_view_costs' => $request->user()->canViewInventoryCosts(),
        ]);
    }

    public function store(
        InventoryTransferRequest $request,
        InventoryTransferService $transfers,
    ): RedirectResponse {
        $store = $this->mainStore();
        $data = $request->validated();
        $destinationWarehouse = Warehouse::query()
            ->whereKey((int) $data['destination_warehouse_id'])
            ->where('store_id', $store->id)
            ->firstOrFail();
        $destinationBranchId = (int) $destinationWarehouse->branch_id;

        if (isset($data['destination_branch_id'])
            && (int) $data['destination_branch_id'] !== $destinationBranchId) {
            throw ValidationException::withMessages([
                'destination_branch_id' => 'شعبهٔ مقصد با انبار مقصد هم‌خوانی ندارد.',
            ]);
        }

        $destinationBranch = Branch::query()
            ->whereKey($destinationBranchId)
            ->where('store_id', $store->id)
            ->first();

        abort_unless(
            $destinationBranch !== null
            && app(BranchContextService::class)->canAccessBranch($request->user(), $destinationBranch),
            403,
        );

        try {
            $transfer = $transfers->transfer(
                $store,
                $data,
                $request->user(),
            );
        } catch (DomainException $exception) {
            throw ValidationException::withMessages(['transfer' => $exception->getMessage()]);
        }

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => "انتقال {$transfer->transfer_number} ثبت شد.",
        ]);

        return to_route('inventory-transfers.index');
    }

    public function show(
        Request $request,
        InventoryTransfer $transfer,
        InventoryTransferService $transfers,
    ): Response {
        abort_unless($request->user()?->canTransferInventory(), 403);
        $store = $this->mainStore();
        $branch = app(BranchContextService::class)->active($request->user(), $store);

        abort_unless(
            (int) $transfer->store_id === (int) $store->id
            && in_array($branch->id, [(int) $transfer->branch_id, (int) $transfer->destination_branch_id], true),
            404,
        );

        return Inertia::render('inventory/transfers/Show', [
            'transfer' => $transfers->detail(
                $transfer,
                $branch->id,
                $request->user()->canViewInventoryCosts(),
            ),
            'can_manage_discrepancy' => $request->user()->canManageStoreSettings(),
            'can_manage_reversal' => $request->user()->canManageStoreSettings(),
            'today' => now()->toDateString(),
        ]);
    }

    public function receive(
        Request $request,
        InventoryTransfer $transfer,
        InventoryTransferService $transfers,
    ): RedirectResponse {
        abort_unless($request->user()?->canTransferInventory(), 403);
        $store = $this->mainStore();
        abort_unless((int) $transfer->store_id === (int) $store->id, 404);
        $branch = app(BranchContextService::class)->active($request->user(), $store);
        abort_unless((int) $transfer->destination_branch_id === (int) $branch->id, 403);
        $validated = $request->validate([
            'submission_token' => ['required', 'uuid'],
            'receipt_date' => ['required', 'date'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.transfer_item_id' => ['required', 'integer'],
            'items.*.quantity' => ['required', 'numeric', 'gte:0', 'decimal:0,3'],
        ]);

        try {
            $transfers->receive(
                $transfer,
                $validated['items'],
                (string) $validated['receipt_date'],
                $request->user(),
                (string) $validated['submission_token'],
                $validated['notes'] ?? null,
            );
        } catch (DomainException $exception) {
            throw ValidationException::withMessages(['receive' => $exception->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => 'دریافت انتقال ثبت شد.']);

        return to_route('inventory-transfers.show', $transfer);
    }

    public function recordDiscrepancy(
        Request $request,
        InventoryTransfer $transfer,
        InventoryTransferService $transfers,
    ): RedirectResponse {
        abort_unless($request->user()?->canManageStoreSettings(), 403);
        $store = $this->mainStore();
        abort_unless((int) $transfer->store_id === (int) $store->id, 404);
        $branch = app(BranchContextService::class)->active($request->user(), $store);
        abort_unless((int) $transfer->destination_branch_id === (int) $branch->id, 403);
        $validated = $request->validate([
            'discrepancy_date' => ['required', 'date'],
            'reason' => ['required', 'string', 'min:10', 'max:2000'],
        ]);

        try {
            $transfers->recordDiscrepancy(
                $transfer,
                (string) $validated['discrepancy_date'],
                (string) $validated['reason'],
                $request->user(),
            );
        } catch (DomainException $exception) {
            throw ValidationException::withMessages(['discrepancy' => $exception->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => 'مغایرت انتقال ثبت شد.']);

        return to_route('inventory-transfers.show', $transfer);
    }

    public function requestReversal(
        Request $request,
        InventoryTransfer $transfer,
        InventoryTransferService $transfers,
    ): RedirectResponse {
        abort_unless($request->user()?->canManageStoreSettings(), 403);
        $store = $this->mainStore();
        abort_unless((int) $transfer->store_id === (int) $store->id, 404);
        $branch = app(BranchContextService::class)->active($request->user(), $store);
        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:10', 'max:2000'],
        ]);

        try {
            $transfers->requestReversal(
                $transfer,
                $branch,
                (string) $validated['reason'],
                $request->user(),
            );
        } catch (DomainException $exception) {
            throw ValidationException::withMessages(['reversal' => $exception->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => 'تأیید ابطال انتقال ثبت شد.']);

        return to_route('inventory-transfers.show', $transfer);
    }

    private function warehouses(Store $store): mixed
    {
        $branch = app(BranchContextService::class)
            ->active(request()->user(), $store);

        return $store->warehouses()
            ->where('branch_id', $branch->id)
            ->where('is_active', true)
            ->orderByDesc('is_default')
            ->orderBy('name')
            ->get(['id', 'code', 'name', 'is_default']);
    }

    private function mainStore(): Store
    {
        return Store::query()->where('code', 'MAIN')->firstOrFail();
    }
}
