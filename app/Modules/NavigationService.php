<?php

namespace App\Modules;

use App\Models\MenuItem;
use App\Models\Store;
use App\Models\User;
use Illuminate\Support\Facades\Route;

class NavigationService
{
    public function __construct(
        private readonly ModuleManager $modules,
        private readonly PermissionService $permissions,
    ) {}

    /**
     * @return array{
     *     sidebar: array<int, array<string, mixed>>,
     *     quick_actions: array<int, array<string, mixed>>,
     *     settings: array<int, array<string, mixed>>
     * }
     */
    public function forUser(Store $store, ?User $user): array
    {
        $result = [
            'sidebar' => [],
            'quick_actions' => [],
            'settings' => [],
        ];

        $placements = MenuItem::query()
            ->with(['placements', 'permissions.permission', 'module'])
            ->where('is_active', true)
            ->whereHas('placements', fn ($query) => $query->where('is_active', true))
            ->get();

        foreach ($placements as $item) {
            if ($item->module !== null && ! $item->module->is_core) {
                try {
                    if (! $this->modules->enabled($item->module->code, $store)) {
                        continue;
                    }
                } catch (\InvalidArgumentException) {
                    continue;
                }
            }

            $roles = is_array($item->roles) ? array_values($item->roles) : [];

            if ($roles !== []
                && ($user === null || ! in_array($user->role->value, $roles, true))) {
                continue;
            }

            $permissionCodes = $item->permissions
                ->pluck('permission.code')
                ->filter()
                ->values()
                ->all();

            if ($permissionCodes !== []) {
                if ($user === null) {
                    continue;
                }

                $allowed = $item->permission_logic === 'all'
                    ? collect($permissionCodes)->every(fn (string $code): bool => $this->permissions->allows($user, $code, $store))
                    : $this->permissions->allowsAny($user, $permissionCodes, $store);

                if (! $allowed) {
                    continue;
                }
            }

            if ($item->type !== 'group'
                && ($item->route_name === null || ! Route::has($item->route_name))) {
                continue;
            }

            foreach ($item->placements as $placement) {
                if (! $placement->is_active) {
                    continue;
                }

                $surface = $placement->surface;

                if (! array_key_exists($surface, $result)) {
                    continue;
                }

                $result[$surface][] = [
                    'id' => $item->id,
                    'code' => $item->code,
                    'label' => $item->label,
                    'type' => $item->type,
                    'href' => $item->type === 'group'
                        ? null
                        : route($item->route_name),
                    'icon' => $item->icon_key ?? 'sparkles',
                    'module' => $item->module?->code,
                    'parent_id' => $placement->parent_menu_item_id,
                    'sort_order' => (int) $placement->sort_order,
                    'permissions' => $permissionCodes,
                    'roles' => $roles,
                ];
            }
        }

        foreach ($result as $surface => $items) {
            $result[$surface] = $this->tree($items);
        }

        return $result;
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, array<string, mixed>>
     */
    private function tree(array $items): array
    {
        $byId = collect($items)->keyBy('id');
        $build = function (?int $parentId) use (&$build, $byId): array {
            return $byId
                ->filter(function (array $item) use ($parentId): bool {
                    if ($parentId === null) {
                        return $item['parent_id'] === null;
                    }

                    return $item['parent_id'] !== null
                        && (int) $item['parent_id'] === $parentId;
                })
                ->sortBy([
                    ['sort_order', 'asc'],
                    ['code', 'asc'],
                ])
                ->map(function (array $item) use (&$build): array {
                    $item['children'] = $build((int) $item['id']);

                    return $item;
                })
                ->filter(fn (array $item): bool => $item['href'] !== null || $item['children'] !== [])
                ->values()
                ->all();
        };

        return $build(null);
    }
}
