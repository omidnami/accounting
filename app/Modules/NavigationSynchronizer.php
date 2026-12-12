<?php

namespace App\Modules;

use App\Models\MenuItem;
use App\Models\MenuItemPermission;
use App\Models\MenuItemPlacement;
use App\Models\Module;
use App\Models\Permission;
use DomainException;
use Illuminate\Support\Facades\Route;

class NavigationSynchronizer
{
    public const SURFACES = ['sidebar', 'quick_actions', 'settings'];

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

            $this->syncModuleMenu($record, $manifest);
        }

        MenuItem::query()
            ->whereNotIn('code', $this->manifestCodes())
            ->update(['is_active' => false]);

        app(NavigationStateService::class)->touchAll('menu');
    }

    private function syncModuleMenu(Module $module, ModuleManifest $manifest): void
    {
        $codes = [];
        $parents = [];

        foreach ($manifest->menuItems as $definition) {
            $itemCode = $definition['code'] ?? null;
            $label = $definition['label'] ?? null;
            $surface = $definition['surface'] ?? null;
            $route = $definition['route'] ?? null;
            $type = is_string($definition['type'] ?? null)
                ? $definition['type']
                : 'item';
            $isGroup = $type === 'group';

            if (! is_string($itemCode) || $itemCode === ''
                || ! is_string($label) || $label === ''
                || ! is_string($surface) || ! in_array($surface, self::SURFACES, true)
                || ! in_array($type, ['item', 'group'], true)
                || (! $isGroup && (! is_string($route) || ! Route::has($route)))) {
                throw new DomainException("MENU_ITEM_INVALID: {$module->code}");
            }

            $roles = array_values(array_filter(
                array_map('strval', (array) ($definition['roles'] ?? [])),
                fn (string $role): bool => $role !== '',
            ));
            $roles = $roles === [] ? null : $roles;

            $codes[] = $itemCode;
            $parentCode = $definition['parent_code'] ?? null;
            $parentCode = is_string($parentCode) && $parentCode !== '' ? $parentCode : null;
            $parents[$itemCode] = $parentCode;

            $item = MenuItem::query()->updateOrCreate(
                ['code' => $itemCode],
                [
                    'store_id' => null,
                    'module_id' => $module->id,
                    'label' => $label,
                    'type' => $type,
                    'icon_key' => is_string($definition['icon'] ?? null)
                        ? $definition['icon']
                        : null,
                    'route_name' => $isGroup ? null : $route,
                    'is_active' => true,
                    'permission_logic' => ($definition['permission_logic'] ?? 'any') === 'all'
                        ? 'all'
                        : 'any',
                    'roles' => $roles,
                    'version' => 1,
                ],
            );

            MenuItemPlacement::query()->updateOrCreate(
                [
                    'menu_item_id' => $item->id,
                    'surface' => $surface,
                ],
                [
                    'parent_menu_item_id' => null,
                    'sort_order' => (int) ($definition['sort_order'] ?? 0),
                    'is_active' => true,
                ],
            );

            $permissionCodes = array_values(array_map(
                'strval',
                (array) ($definition['permissions'] ?? []),
            ));

            $permissionIds = Permission::query()
                ->whereIn('code', $permissionCodes)
                ->pluck('id')
                ->all();

            if (count($permissionIds) !== count(array_unique($permissionCodes))) {
                throw new DomainException("MENU_PERMISSION_UNKNOWN: {$itemCode}");
            }

            MenuItemPermission::query()
                ->where('menu_item_id', $item->id)
                ->whereNotIn('permission_id', $permissionIds)
                ->delete();

            foreach ($permissionIds as $permissionId) {
                MenuItemPermission::query()->firstOrCreate([
                    'menu_item_id' => $item->id,
                    'permission_id' => $permissionId,
                ]);
            }
        }

        foreach ($parents as $itemCode => $parentCode) {
            if ($parentCode === null) {
                continue;
            }

            $parent = MenuItem::query()->where('code', $parentCode)->first();
            $item = MenuItem::query()->where('code', $itemCode)->first();

            if ($parent !== null && $item !== null) {
                MenuItemPlacement::query()
                    ->where('menu_item_id', $item->id)
                    ->update(['parent_menu_item_id' => $parent->id]);
            }
        }

        MenuItem::query()
            ->where('module_id', $module->id)
            ->whereNotIn('code', $codes)
            ->update(['is_active' => false]);
    }

    /**
     * @return array<int, string>
     */
    private function manifestCodes(): array
    {
        $codes = [];

        foreach ($this->registry->all() as $manifest) {
            foreach ($manifest->menuItems as $item) {
                if (is_string($item['code'] ?? null)) {
                    $codes[] = $item['code'];
                }
            }
        }

        return $codes;
    }
}
