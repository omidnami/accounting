<?php

namespace App\Services\Branches;

use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\Store;
use App\Models\User;
use DomainException;

class BranchContextService
{
    public function active(User $user, Store $store): Branch
    {
        if ($user->getAttribute('role') instanceof UserRole
            && $user->canSwitchBranches()
            && session()->has('active_branch_id')) {
            $sessionBranch = Branch::query()
                ->where('store_id', $store->id)
                ->where('is_active', true)
                ->find((int) session('active_branch_id'));

            if ($sessionBranch !== null) {
                return $sessionBranch;
            }
        }

        $query = Branch::query()
            ->where('store_id', $store->id)
            ->where('is_active', true);

        if ($user->branch_id !== null) {
            $query->whereKey($user->branch_id);
        } else {
            $query->where('is_default', true);
        }

        return $query->first()
            ?? throw new DomainException('شعبهٔ فعالی برای این کاربر وجود ندارد.');
    }

    public function switch(User $user, Branch $branch): void
    {
        if (! ($user->getAttribute('role') instanceof UserRole) || ! $user->canSwitchBranches()) {
            throw new DomainException('سوئیچ شعبه برای این کاربر مجاز نیست.');
        }

        if (! $branch->is_active) {
            throw new DomainException('شعبهٔ غیرفعال قابل انتخاب نیست.');
        }

        session(['active_branch_id' => $branch->id]);
    }
}
