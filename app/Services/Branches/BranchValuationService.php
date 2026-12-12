<?php

namespace App\Services\Branches;

use App\Enums\InventoryReservationStatus;
use App\Enums\ValuationMethod;
use App\Models\Branch;
use App\Models\FiscalYear;
use App\Models\InventoryBalance;
use App\Models\InventoryBatchBalance;
use App\Models\InventoryCostLayer;
use App\Models\InventoryMovement;
use App\Models\InventoryReservation;
use App\Models\User;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class BranchValuationService
{
    /**
     * @return array{
     *     locked: bool,
     *     locked_since: string|null,
     *     current_fiscal_year_id: int|null,
     *     current_fiscal_year_title: string|null,
     *     exception_available: bool,
     *     blockers: array<int, string>,
     *     changed_in_current_year: bool,
     *     last_changed_at: string|null
     * }
     */
    public function status(Branch $branch): array
    {
        $firstMovementDate = InventoryMovement::query()
            ->where('branch_id', $branch->id)
            ->min('movement_date');
        $firstMovementDate ??= $branch->valuation_locked_at?->toDateString();
        $locked = $branch->valuation_locked_at !== null || $firstMovementDate !== null;
        $fiscalYear = FiscalYear::query()
            ->where('store_id', $branch->store_id)
            ->where('is_current', true)
            ->first();
        $blockers = [];
        $changedInCurrentYear = $fiscalYear !== null
            && (int) $branch->valuation_method_changed_fiscal_year_id === (int) $fiscalYear->id;

        if ($locked) {
            if ($fiscalYear === null) {
                $blockers[] = 'سال مالی جاری برای بررسی استثنای سال جدید پیدا نشد.';
            } else {
                $today = CarbonImmutable::today();

                if ($fiscalYear->starts_on->isAfter($today)
                    || $fiscalYear->ends_on->isBefore($today)) {
                    $blockers[] = 'تاریخ جاری داخل سال مالی جاری نیست.';
                }

                if ($firstMovementDate === null
                    || (string) $firstMovementDate >= $fiscalYear->starts_on->toDateString()) {
                    $blockers[] = 'اولین گردش انبار در سال مالی جاری ثبت شده است.';
                }

                if ($changedInCurrentYear) {
                    $blockers[] = 'روش ارزش‌گذاری در این سال مالی قبلاً تغییر کرده است.';
                }
            }

            if (InventoryBalance::query()
                ->where('branch_id', $branch->id)
                ->where('quantity', '!=', 0)
                ->exists()) {
                $blockers[] = 'موجودی یکی از انبارهای شعبه صفر نیست.';
            }

            if (InventoryBatchBalance::query()
                ->where('branch_id', $branch->id)
                ->where('quantity', '!=', 0)
                ->exists()) {
                $blockers[] = 'موجودی یکی از لات‌های شعبه صفر نیست.';
            }

            if (InventoryCostLayer::query()
                ->where('branch_id', $branch->id)
                ->where(function ($query): void {
                    $query->where('quantity_remaining', '!=', 0)
                        ->orWhere('value_remaining', '!=', 0);
                })
                ->exists()) {
                $blockers[] = 'لایهٔ هزینهٔ باز در شعبه وجود دارد.';
            }

            if (InventoryReservation::query()
                ->where('branch_id', $branch->id)
                ->where('status', InventoryReservationStatus::Active)
                ->exists()) {
                $blockers[] = 'رزرو فعال در شعبه وجود دارد.';
            }

            if ($this->hasGoodsInTransit($branch)) {
                $blockers[] = 'کالای در راه مربوط به شعبه وجود دارد.';
            }
        }

        return [
            'locked' => $locked,
            'locked_since' => $branch->valuation_locked_at?->toDateString()
                ?? ($firstMovementDate === null ? null : (string) $firstMovementDate),
            'current_fiscal_year_id' => $fiscalYear?->id,
            'current_fiscal_year_title' => $fiscalYear?->title,
            'exception_available' => $locked && $blockers === [],
            'blockers' => $blockers,
            'changed_in_current_year' => $changedInCurrentYear,
            'last_changed_at' => $branch->valuation_method_changed_at?->toDateTimeString(),
        ];
    }

    public function assertChangeAllowed(
        Branch $branch,
        ValuationMethod $requested,
        User $actor,
        bool $approved,
        ?string $reason,
    ): bool {
        if ($requested === $branch->valuation_method) {
            return false;
        }

        $status = $this->status($branch);

        if (! $status['locked']) {
            return false;
        }

        if (! $actor->canManageBranches()) {
            throw new DomainException('تغییر روش ارزش‌گذاری فقط توسط مدیر و با تأیید مالی مجاز است.');
        }

        if (! $status['exception_available']) {
            throw new DomainException(
                'تغییر روش ارزش‌گذاری در این سال مجاز نیست: '
                .implode(' ', $status['blockers']),
            );
        }

        if (! $approved) {
            throw new DomainException('تغییر روش در سال جدید نیازمند تأیید صریح مدیر مالی است.');
        }

        if (mb_strlen(trim((string) $reason)) < 10) {
            throw new DomainException('دلیل تغییر روش ارزش‌گذاری باید حداقل ۱۰ نویسه باشد.');
        }

        return true;
    }

    private function hasGoodsInTransit(Branch $branch): bool
    {
        if (! Schema::hasColumn('inventory_transfers', 'status')) {
            return false;
        }

        return DB::table('inventory_transfers')
            ->where(function ($query) use ($branch): void {
                $query->where('branch_id', $branch->id);

                if (Schema::hasColumn('inventory_transfers', 'destination_branch_id')) {
                    $query->orWhere('destination_branch_id', $branch->id);
                }
            })
            ->whereIn('status', ['pending', 'sent', 'in_transit', 'partially_received', 'receiving'])
            ->exists();
    }
}
