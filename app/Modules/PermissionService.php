<?php

namespace App\Modules;

use App\Models\Permission;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\Store;
use App\Models\User;
use Illuminate\Support\Facades\Schema;

class PermissionService
{
    public function __construct(
        private readonly ModuleManager $modules,
    ) {}

    public function allows(
        User $user,
        string $code,
        ?Store $store = null,
        ?int $branchId = null,
    ): bool {
        if ($user->is_active === false) {
            return false;
        }

        if ($user->getAttribute('role') === null) {
            return false;
        }

        if (! Schema::hasTable('permissions') || Permission::query()->count() === 0) {
            return $this->legacyAllows($user, $code);
        }

        $permission = Permission::query()
            ->with('module')
            ->where('code', $code)
            ->where('is_active', true)
            ->first();

        if ($permission === null) {
            return false;
        }

        $store ??= Store::query()->where('code', 'MAIN')->first();

        if ($store === null) {
            return false;
        }

        if (! $permission->module?->is_core
            && ($permission->module === null || ! $this->modules->enabled($permission->module->code, $store))) {
            return false;
        }

        $roleCode = $user->role->value;

        $role = Role::query()
            ->where('code', $roleCode)
            ->where('is_active', true)
            ->first();

        if ($role === null) {
            return false;
        }

        $grant = RolePermission::query()
            ->where('role_id', $role->id)
            ->where('permission_id', $permission->id)
            ->first();

        if ($grant === null) {
            return false;
        }

        $allowedScopes = $permission->scopes()->pluck('scope')->all();

        if (! in_array($grant->scope, $allowedScopes, true)) {
            return false;
        }

        return match ($grant->scope) {
            'global', 'store' => true,
            'branch' => $branchId !== null && (int) $user->branch_id === $branchId,
            default => false,
        };
    }

    /**
     * @param  array<int, string>  $permissions
     */
    public function allowsAny(
        User $user,
        array $permissions,
        ?Store $store = null,
        ?int $branchId = null,
    ): bool {
        foreach ($permissions as $permission) {
            if ($this->allows($user, $permission, $store, $branchId)) {
                return true;
            }
        }

        return false;
    }

    private function legacyAllows(User $user, string $code): bool
    {
        if ($code === 'core.modules.lifecycle.manage') {
            return $user->canManageStoreSettings();
        }

        if (str_starts_with($code, 'pos.')) {
            if (! $user->canManageSales()) {
                return false;
            }

            return $code !== 'pos.check.resolve' || $user->canManageChecks();
        }

        return false;
    }
}
