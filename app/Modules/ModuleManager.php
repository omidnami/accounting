<?php

namespace App\Modules;

use App\Enums\ModuleStatus;
use App\Models\Module;
use App\Models\Store;
use App\Models\StoreModule;
use App\Models\User;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

class ModuleManager
{
    public function __construct(
        private readonly ModuleRegistry $registry,
    ) {}

    public function enabled(string $code, ?Store $store = null): bool
    {
        $manifest = $this->registry->get($code);

        if ($manifest->isCore) {
            return true;
        }

        if ($store === null) {
            $store = Store::query()->where('code', 'MAIN')->first();
        }

        if ($store === null) {
            return false;
        }

        if (Schema::hasTable('store_modules')) {
            $override = StoreModule::query()
                ->where('store_id', $store->id)
                ->where('module', $code)
                ->first();

            if ($override !== null) {
                if ($override->status !== ModuleStatus::Enabled) {
                    return false;
                }

                if ($override->installed_manifest_hash !== null
                    && ! hash_equals($override->installed_manifest_hash, $manifest->manifestHash())) {
                    return false;
                }

                if (Schema::hasTable('modules')) {
                    $record = Module::query()->where('code', $code)->first();

                    if ($record !== null && ! $record->is_active) {
                        return false;
                    }
                }

                return $this->dependenciesEnabled($manifest, $store);
            }
        }

        if (Schema::hasTable('modules')) {
            $module = Module::query()->where('code', $code)->first();

            if ($module !== null && ! $module->is_active) {
                return false;
            }
        }

        return in_array($code, (array) config('modules.enabled', []), true)
            && $this->dependenciesEnabled($manifest, $store);
    }

    public function status(string $code, Store $store): ?ModuleStatus
    {
        $this->registry->get($code);

        if (! Schema::hasTable('store_modules')) {
            return null;
        }

        $status = StoreModule::query()
            ->where('store_id', $store->id)
            ->where('module', $code)
            ->value('status');

        return $status === null
            ? null
            : ModuleStatus::from((string) $status);
    }

    /**
     * @return array<int, string>
     */
    public function profiles(string $name): array
    {
        return $this->registry->get($name)->profiles;
    }

    /** @return array<string, ModuleManifest> */
    public function catalog(): array
    {
        return $this->registry->all();
    }

    /**
     * @return array<int, array{module: string, title: string, href: string, icon: string, roles: array<int, string>}>
     */
    public function uiContributions(Store $store, ?User $user = null): array
    {
        $items = [];

        foreach ($this->registry->all() as $code => $manifest) {
            if (! $this->enabled($code, $store)) {
                continue;
            }

            foreach ($manifest->ui as $contribution) {
                $route = $contribution['route'] ?? null;

                if (! is_string($route) || ! Route::has($route)) {
                    continue;
                }

                $permissions = array_values(array_map(
                    'strval',
                    (array) ($contribution['permissions'] ?? []),
                ));

                if ($permissions !== []
                    && ($user === null || ! $user->canAnyPermission($permissions, $store))) {
                    continue;
                }

                $items[] = [
                    'module' => $code,
                    'title' => (string) ($contribution['title'] ?? $manifest->label),
                    'href' => route($route),
                    'icon' => (string) ($contribution['icon'] ?? 'sparkles'),
                    'roles' => array_values(array_map(
                        'strval',
                        (array) ($contribution['roles'] ?? []),
                    )),
                ];
            }
        }

        return $items;
    }

    private function dependenciesEnabled(ModuleManifest $manifest, Store $store): bool
    {
        foreach ($manifest->dependencies as $dependency) {
            if (! $this->enabled($dependency['code'], $store)) {
                return false;
            }
        }

        return true;
    }
}
