<?php

namespace App\Http\Controllers;

use App\Http\Requests\WarehouseRequest;
use App\Http\Requests\WarehouseStatusRequest;
use App\Models\Store;
use App\Models\Warehouse;
use App\Services\Branches\BranchContextService;
use App\Services\Branches\WarehouseService;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class WarehouseController extends Controller
{
    public function index(
        Request $request,
        BranchContextService $branches,
    ): Response {
        $this->authorizeAccess($request);
        $store = $this->mainStore();
        $branch = $branches->active($request->user(), $store);
        $warehouses = Warehouse::query()
            ->where('store_id', $store->id)
            ->where('branch_id', $branch->id)
            ->withCount(['inventoryMovements', 'inventoryBalances'])
            ->orderByDesc('is_default')
            ->orderByDesc('is_active')
            ->orderBy('name')
            ->get()
            ->map(fn (Warehouse $warehouse): array => [
                'id' => $warehouse->id,
                'code' => $warehouse->code,
                'name' => $warehouse->name,
                'location' => $warehouse->location,
                'is_default' => $warehouse->is_default,
                'is_active' => $warehouse->is_active,
                'activated_on' => $warehouse->activated_on?->toDateString(),
                'movements_count' => $warehouse->inventory_movements_count,
                'balances_count' => $warehouse->inventory_balances_count,
            ]);

        $defaultWarehouse = $warehouses->firstWhere('is_default', true);

        return Inertia::render('warehouses/Index', [
            'branch' => ['id' => $branch->id, 'name' => $branch->name],
            'warehouses' => $warehouses,
            'summary' => [
                'total' => $warehouses->count(),
                'active' => $warehouses->where('is_active', true)->count(),
                'inactive' => $warehouses->where('is_active', false)->count(),
                'default' => is_array($defaultWarehouse) ? $defaultWarehouse['name'] : null,
            ],
        ]);
    }

    public function create(Request $request): Response
    {
        $this->authorizeAccess($request);
        $store = $this->mainStore();
        $branch = app(BranchContextService::class)->active($request->user(), $store);

        return Inertia::render('warehouses/Form', [
            'warehouse' => null,
            'branch' => ['id' => $branch->id, 'name' => $branch->name],
            'default_available' => ! Warehouse::query()
                ->where('branch_id', $branch->id)
                ->where('is_default', true)
                ->exists(),
        ]);
    }

    public function store(
        WarehouseRequest $request,
        WarehouseService $warehouses,
        BranchContextService $branches,
    ): RedirectResponse {
        $store = $this->mainStore();
        $branch = $branches->active($request->user(), $store);

        try {
            $warehouse = $warehouses->create(
                $store,
                $branch,
                $this->data($request->validated()),
                $request->user(),
            );
        } catch (DomainException $exception) {
            throw ValidationException::withMessages(['warehouse' => $exception->getMessage()]);
        }

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => "انبار «{$warehouse->name}» ایجاد شد.",
        ]);

        return to_route('warehouses.index');
    }

    public function edit(Request $request, Warehouse $warehouse): Response
    {
        $this->authorizeAccess($request);
        $this->assertWarehouse($warehouse);

        return Inertia::render('warehouses/Form', [
            'warehouse' => [
                'id' => $warehouse->id,
                'code' => $warehouse->code,
                'name' => $warehouse->name,
                'location' => $warehouse->location,
                'is_default' => $warehouse->is_default,
                'is_active' => $warehouse->is_active,
            ],
            'branch' => [
                'id' => $warehouse->branch_id,
                'name' => $warehouse->branch->name,
            ],
            'default_available' => false,
        ]);
    }

    public function update(
        WarehouseRequest $request,
        Warehouse $warehouse,
        WarehouseService $warehouses,
    ): RedirectResponse {
        $this->assertWarehouse($warehouse);

        try {
            $updated = $warehouses->update(
                $warehouse,
                $this->data($request->validated()),
                $request->user(),
            );
        } catch (DomainException $exception) {
            throw ValidationException::withMessages(['warehouse' => $exception->getMessage()]);
        }

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => "انبار «{$updated->name}» ذخیره شد.",
        ]);

        return to_route('warehouses.index');
    }

    public function status(
        WarehouseStatusRequest $request,
        Warehouse $warehouse,
        WarehouseService $warehouses,
    ): RedirectResponse {
        $this->assertWarehouse($warehouse);

        try {
            $updated = $warehouses->setActive(
                $warehouse,
                (bool) $request->validated('is_active'),
                $request->user(),
            );
        } catch (DomainException $exception) {
            throw ValidationException::withMessages(['warehouse' => $exception->getMessage()]);
        }

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => $updated->is_active
                ? "انبار «{$updated->name}» فعال شد."
                : "انبار «{$updated->name}» غیرفعال شد.",
        ]);

        return to_route('warehouses.index');
    }

    public function destroy(
        Request $request,
        Warehouse $warehouse,
        WarehouseService $warehouses,
    ): RedirectResponse {
        $this->authorizeAccess($request);
        $this->assertWarehouse($warehouse);

        try {
            $warehouses->delete($warehouse, $request->user());
        } catch (DomainException $exception) {
            throw ValidationException::withMessages(['warehouse' => $exception->getMessage()]);
        }

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => 'انبار بدون گردش حذف شد.',
        ]);

        return to_route('warehouses.index');
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{code: string, name: string, location: string|null, is_default: bool}
     */
    private function data(array $data): array
    {
        return [
            'code' => (string) $data['code'],
            'name' => (string) $data['name'],
            'location' => isset($data['location']) && trim((string) $data['location']) !== ''
                ? trim((string) $data['location'])
                : null,
            'is_default' => (bool) $data['is_default'],
        ];
    }

    private function assertWarehouse(Warehouse $warehouse): void
    {
        $store = $this->mainStore();
        $branch = app(BranchContextService::class)->active(request()->user(), $store);
        abort_unless(
            (int) $warehouse->store_id === (int) $store->id
            && (int) $warehouse->branch_id === (int) $branch->id,
            404,
        );
    }

    private function authorizeAccess(Request $request): void
    {
        abort_unless($request->user()?->canManageWarehouses(), 403);
    }

    private function mainStore(): Store
    {
        return Store::query()->where('code', 'MAIN')->firstOrFail();
    }
}
