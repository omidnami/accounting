<?php

namespace App\Services\Branches;

use App\Enums\BranchOpeningStatus;
use App\Enums\BranchStatus;
use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\Store;
use App\Models\User;
use DomainException;
use Illuminate\Support\Collection;

class BranchContextService
{
    public function active(User $user, Store $store): Branch
    {
        $allowed = $this->allowedBranches($user, $store);

        if ($user->getAttribute('role') instanceof UserRole
            && $user->canSwitchBranches()
            && session()->has('active_branch_id')) {
            $sessionBranch = $allowed->firstWhere(
                'id',
                (int) session('active_branch_id'),
            );

            if ($sessionBranch !== null) {
                return $sessionBranch;
            }
        }

        if ($user->branch_id !== null) {
            $primary = $allowed->firstWhere('id', (int) $user->branch_id);

            if ($primary !== null) {
                return $primary;
            }
        }

        $default = $allowed->firstWhere('is_default', true);

        return $default
            ?? $allowed->first()
            ?? throw new DomainException('شعبهٔ فعالی برای این کاربر وجود ندارد.');
    }

    /**
     * @return Collection<int, Branch>
     */
    public function allowedBranches(User $user, Store $store): Collection
    {
        $query = Branch::query()
            ->where('store_id', $store->id)
            ->where('is_active', true)
            ->where('lifecycle_status', BranchStatus::Active)
            ->where('opening_status', '!=', BranchOpeningStatus::Pending->value);

        if ($user->getAttribute('role') === UserRole::Manager) {
            return $query
                ->orderByDesc('is_default')
                ->orderBy('name')
                ->get([
                    'id',
                    'store_id',
                    'code',
                    'name',
                    'is_default',
                    'is_active',
                    'lifecycle_status',
                    'opening_status',
                ]);
        }

        $ids = [];

        if ($user->branch_id !== null) {
            $ids[] = (int) $user->branch_id;
        }

        if (in_array($user->getAttribute('role'), [
            UserRole::Accountant,
            UserRole::Viewer,
        ], true)) {
            $ids = array_merge(
                $ids,
                $user->allowedBranches()
                    ->where('branches.store_id', $store->id)
                    ->pluck('branches.id')
                    ->map(fn ($id): int => (int) $id)
                    ->all(),
            );
        }

        $ids = array_values(array_unique($ids));

        if ($ids !== []) {
            $branches = (clone $query)
                ->whereIn('id', $ids)
                ->orderByDesc('is_default')
                ->orderBy('name')
                ->get([
                    'id',
                    'store_id',
                    'code',
                    'name',
                    'is_default',
                    'is_active',
                    'lifecycle_status',
                    'opening_status',
                ]);

            if ($branches->isNotEmpty()) {
                return $branches;
            }
        }

        $fallback = (clone $query)
            ->orderByDesc('is_default')
            ->orderBy('id')
            ->limit(1)
            ->get([
                'id',
                'store_id',
                'code',
                'name',
                'is_default',
                'is_active',
                'lifecycle_status',
                'opening_status',
            ]);

        return $fallback;
    }

    public function canAccessBranch(User $user, Branch $branch): bool
    {
        if (! $branch->is_active
            || $branch->lifecycle_status !== BranchStatus::Active
            || $branch->opening_status === BranchOpeningStatus::Pending) {
            return false;
        }

        $store = $branch->store()->first();

        if ($store === null) {
            return false;
        }

        return $this->allowedBranches($user, $store)
            ->contains(fn (Branch $allowed): bool => (int) $allowed->id === (int) $branch->id);
    }

    public function switch(User $user, Branch $branch): void
    {
        if (! ($user->getAttribute('role') instanceof UserRole) || ! $user->canSwitchBranches()) {
            throw new DomainException('سوئیچ شعبه برای این کاربر مجاز نیست.');
        }

        if (! $this->canAccessBranch($user, $branch)) {
            throw new DomainException('دسترسی به این شعبه برای کاربر مجاز نیست.');
        }

        session(['active_branch_id' => $branch->id]);
    }
}
