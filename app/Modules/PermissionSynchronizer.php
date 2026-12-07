<?php

namespace App\Modules;

use App\Models\Module;
use App\Models\Permission;
use App\Models\PermissionScope;
use App\Models\Role;
use App\Models\RolePermission;
use DomainException;

class PermissionSynchronizer
{
    public function __construct(
        private readonly ModuleRegistry $registry,
    ) {}

    public function sync(?string $module = null): void
    {
        $manifests = $this->registry->all();

        if ($module !== null) {
            $this->registry->get($module);
            $manifests = [$module => $manifests[$module]];
        }

        foreach ($manifests as $code => $manifest) {
            $record = Module::query()->where('code', $code)->first();

            if ($record === null) {
                continue;
            }

            $this->syncModulePermissions($record, $manifest);
        }

        if (Role::query()->count() === 0) {
            $this->seedSystemRoles();
        }

        app(NavigationStateService::class)->touchAll('permission');
    }

    private function syncModulePermissions(Module $module, ModuleManifest $manifest): void
    {
        $codes = [];

        foreach ($manifest->permissions as $definition) {
            $permissionCode = $definition['code'] ?? null;

            if (! is_string($permissionCode)
                || preg_match('/^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]+)+$/', $permissionCode) !== 1) {
                throw new DomainException("PERMISSION_CODE_INVALID: {$module->code}");
            }

            $separator = strrpos($permissionCode, '.');

            if ($separator === false) {
                throw new DomainException("PERMISSION_CODE_INVALID: {$permissionCode}");
            }

            $namespace = substr($permissionCode, 0, $separator);
            $key = substr($permissionCode, $separator + 1);
            $codes[] = $permissionCode;

            $permission = Permission::query()->updateOrCreate(
                ['code' => $permissionCode],
                [
                    'module_id' => $module->id,
                    'namespace' => $namespace,
                    'permission_key' => $key,
                    'label' => (string) ($definition['label'] ?? $permissionCode),
                    'is_system' => $module->is_core,
                    'is_active' => true,
                ],
            );

            $scopes = $definition['scopes'] ?? ['store'];
            if (! is_array($scopes) || $scopes === []) {
                $scopes = ['store'];
            }

            PermissionScope::query()
                ->where('permission_id', $permission->id)
                ->whereNotIn('scope', $scopes)
                ->delete();

            foreach (array_unique(array_map('strval', $scopes)) as $scope) {
                PermissionScope::query()->firstOrCreate([
                    'permission_id' => $permission->id,
                    'scope' => $scope,
                ]);
            }
        }

        Permission::query()
            ->where('module_id', $module->id)
            ->whereNotIn('code', $codes)
            ->update(['is_active' => false]);
    }

    public function seedSystemRoles(): void
    {
        $grantScope = (string) config('permissions.grant_scope', 'store');

        foreach ((array) config('permissions.roles', []) as $code => $roleConfig) {
            if (! is_string($code) || ! is_array($roleConfig)) {
                continue;
            }

            $role = Role::query()->updateOrCreate(
                ['code' => $code],
                [
                    'label' => (string) ($roleConfig['label'] ?? $code),
                    'is_system' => true,
                    'is_active' => true,
                ],
            );

            foreach ((array) ($roleConfig['permissions'] ?? []) as $permissionCode) {
                $permission = Permission::query()
                    ->where('code', (string) $permissionCode)
                    ->where('is_active', true)
                    ->first();

                if ($permission === null) {
                    continue;
                }

                $allowedScopes = $permission->scopes()->pluck('scope')->all();
                $scope = in_array($grantScope, $allowedScopes, true)
                    ? $grantScope
                    : ($allowedScopes[0] ?? 'store');

                RolePermission::query()->firstOrCreate(
                    [
                        'role_id' => $role->id,
                        'permission_id' => $permission->id,
                    ],
                    [
                        'scope' => $scope,
                    ],
                );
            }
        }
    }
}
