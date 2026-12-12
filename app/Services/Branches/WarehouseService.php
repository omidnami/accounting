<?php

namespace App\Services\Branches;

use App\Models\Branch;
use App\Models\InventoryBalance;
use App\Models\InventoryBatchBalance;
use App\Models\InventoryMovement;
use App\Models\InventoryOpening;
use App\Models\InventoryTransfer;
use App\Models\OpeningBalanceLine;
use App\Models\PosSession;
use App\Models\ProductSerial;
use App\Models\StockCount;
use App\Models\Store;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Audit\AuditLogService;
use DomainException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

class WarehouseService
{
    public function __construct(
        private readonly AuditLogService $audit,
    ) {}

    /**
     * @param  array{code: string, name: string, location: string|null, is_default: bool}  $data
     */
    public function create(Store $store, Branch $branch, array $data, User $actor): Warehouse
    {
        $this->assertBranch($store, $branch);

        try {
            return DB::transaction(function () use ($store, $branch, $data): Warehouse {
                $isDefault = (bool) $data['is_default'];

                if ($isDefault) {
                    $this->clearDefaults($branch);
                }

                $warehouse = Warehouse::query()->create([
                    'store_id' => $store->id,
                    'branch_id' => $branch->id,
                    'code' => mb_strtoupper(trim($data['code']), 'UTF-8'),
                    'name' => trim($data['name']),
                    'location' => $data['location'],
                    'is_default' => $isDefault,
                    'is_active' => true,
                    'activated_on' => now()->toDateString(),
                ]);

                $this->audit->record('created', $warehouse, [], [
                    'code' => $warehouse->code,
                    'name' => $warehouse->name,
                    'is_default' => $warehouse->is_default,
                    'is_active' => true,
                ], "ایجاد انبار {$warehouse->code}");

                return $warehouse->refresh();
            }, attempts: 3);
        } catch (UniqueConstraintViolationException) {
            throw new DomainException('کد انبار در این شعبه قبلاً استفاده شده است.');
        }
    }

    /**
     * @param  array{code: string, name: string, location: string|null, is_default: bool}  $data
     */
    public function update(Warehouse $warehouse, array $data, User $actor): Warehouse
    {
        try {
            return DB::transaction(function () use ($warehouse, $data): Warehouse {
                $locked = Warehouse::query()
                    ->whereKey($warehouse->getKey())
                    ->lockForUpdate()
                    ->firstOrFail();
                $store = Store::query()->findOrFail($locked->store_id);
                $branch = Branch::query()->findOrFail($locked->branch_id);
                $this->assertBranch($store, $branch);

                $isDefault = (bool) $data['is_default'];

                if (! $isDefault && $locked->is_default) {
                    throw new DomainException('برای برداشتن پیش‌فرض، ابتدا انبار دیگری را پیش‌فرض کنید.');
                }

                if ($isDefault) {
                    $this->clearDefaults($branch, $locked->id);
                }

                $locked->update([
                    'code' => mb_strtoupper(trim($data['code']), 'UTF-8'),
                    'name' => trim($data['name']),
                    'location' => $data['location'],
                    'is_default' => $isDefault,
                ]);

                $this->audit->record('updated', $locked, $data, [
                    'code' => $locked->code,
                    'name' => $locked->name,
                    'location' => $locked->location,
                    'is_default' => $locked->is_default,
                ], "ویرایش انبار {$locked->code}");

                return $locked->refresh();
            }, attempts: 3);
        } catch (UniqueConstraintViolationException) {
            throw new DomainException('کد انبار در این شعبه قبلاً استفاده شده است.');
        }
    }

    public function setActive(Warehouse $warehouse, bool $active, User $actor): Warehouse
    {
        return DB::transaction(function () use ($warehouse, $active): Warehouse {
            $locked = Warehouse::query()
                ->whereKey($warehouse->getKey())
                ->lockForUpdate()
                ->firstOrFail();
            $branch = Branch::query()->findOrFail($locked->branch_id);
            $store = Store::query()->findOrFail($locked->store_id);
            $this->assertBranch($store, $branch);

            if (! $active) {
                $this->assertCanDeactivate($locked, $branch);
            }

            $isDefault = $active && ($locked->is_default
                || ! Warehouse::query()
                    ->where('branch_id', $branch->id)
                    ->where('is_active', true)
                    ->where('is_default', true)
                    ->whereKeyNot($locked->id)
                    ->exists());

            if ($isDefault) {
                $this->clearDefaults($branch, $locked->id);
            }

            $locked->update([
                'is_active' => $active,
                'is_default' => $isDefault,
                'activated_on' => $active
                    ? ($locked->activated_on ?? now()->toDateString())
                    : $locked->activated_on,
            ]);

            $this->audit->record('status_changed', $locked, [
                'is_active' => ! $active,
            ], [
                'is_active' => $active,
            ], $active ? 'فعال‌سازی انبار' : 'غیرفعال‌سازی انبار');

            return $locked->refresh();
        }, attempts: 3);
    }

    public function delete(Warehouse $warehouse, User $actor): void
    {
        DB::transaction(function () use ($warehouse): void {
            $locked = Warehouse::query()
                ->whereKey($warehouse->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->is_default) {
                throw new DomainException('انبار پیش‌فرض قابل حذف نیست؛ ابتدا انبار پیش‌فرض دیگری تعیین کنید.');
            }

            if ($this->hasUsage($locked)) {
                throw new DomainException('انبار دارای گردش، موجودی یا سند قابل حذف نیست؛ آن را غیرفعال کنید.');
            }

            $this->audit->record('deleted', $locked, [
                'code' => $locked->code,
                'name' => $locked->name,
                'is_active' => $locked->is_active,
            ], [], "حذف انبار {$locked->code}");

            $locked->delete();
        }, attempts: 3);
    }

    private function assertCanDeactivate(Warehouse $warehouse, Branch $branch): void
    {
        if (! $warehouse->is_active) {
            return;
        }

        if (InventoryTransfer::query()
            ->whereIn('status', ['in_transit', 'partially_received'])
            ->where(function ($query) use ($warehouse): void {
                $query->where('source_warehouse_id', $warehouse->id)
                    ->orWhere('destination_warehouse_id', $warehouse->id);
            })
            ->exists()) {
            throw new DomainException('انبار دارای انتقال در راه یا دریافت جزئی است و قابل غیرفعال‌سازی نیست.');
        }

        $otherActive = Warehouse::query()
            ->where('branch_id', $branch->id)
            ->where('is_active', true)
            ->whereKeyNot($warehouse->id)
            ->orderByDesc('is_default')
            ->orderBy('id')
            ->first();

        if ($otherActive === null) {
            throw new DomainException('حداقل یک انبار فعال باید در شعبه باقی بماند.');
        }

        if ($warehouse->is_default) {
            $this->clearDefaults($branch, $warehouse->id);
            $otherActive->update(['is_default' => true]);
        }
    }

    private function hasUsage(Warehouse $warehouse): bool
    {
        return InventoryMovement::query()->where('warehouse_id', $warehouse->id)->exists()
            || InventoryBalance::query()->where('warehouse_id', $warehouse->id)->exists()
            || InventoryBatchBalance::query()->where('warehouse_id', $warehouse->id)->exists()
            || ProductSerial::query()->where('warehouse_id', $warehouse->id)->exists()
            || StockCount::query()->where('warehouse_id', $warehouse->id)->exists()
            || InventoryTransfer::query()
                ->where(fn ($query) => $query
                    ->where('source_warehouse_id', $warehouse->id)
                    ->orWhere('destination_warehouse_id', $warehouse->id))
                ->exists()
            || InventoryOpening::query()->where('warehouse_id', $warehouse->id)->exists()
            || OpeningBalanceLine::query()->where('warehouse_id', $warehouse->id)->exists()
            || PosSession::query()->where('warehouse_id', $warehouse->id)->exists();
    }

    private function clearDefaults(Branch $branch, ?int $exceptId = null): void
    {
        Warehouse::query()
            ->where('branch_id', $branch->id)
            ->where('is_default', true)
            ->when($exceptId !== null, fn ($query) => $query->whereKeyNot($exceptId))
            ->update(['is_default' => false]);
    }

    private function assertBranch(Store $store, Branch $branch): void
    {
        if ((int) $branch->store_id !== (int) $store->id || ! $branch->is_active) {
            throw new DomainException('شعبه انبار باید فعال و متعلق به فروشگاه باشد.');
        }
    }
}
