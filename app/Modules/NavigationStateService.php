<?php

namespace App\Modules;

use App\Models\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class NavigationStateService
{
    /**
     * @return array{menu_version: int, permission_version: int, module_state_version: int}
     */
    public function versions(Store $store): array
    {
        if (! Schema::hasTable('store_navigation_state')) {
            return [
                'menu_version' => 0,
                'permission_version' => 0,
                'module_state_version' => 0,
            ];
        }

        $row = DB::table('store_navigation_state')
            ->where('store_id', $store->id)
            ->first(['menu_version', 'permission_version', 'module_state_version']);

        return [
            'menu_version' => (int) ($row->menu_version ?? 0),
            'permission_version' => (int) ($row->permission_version ?? 0),
            'module_state_version' => (int) ($row->module_state_version ?? 0),
        ];
    }

    public function touch(Store $store, string $component): void
    {
        $column = match ($component) {
            'menu' => 'menu_version',
            'permission' => 'permission_version',
            'module' => 'module_state_version',
            default => throw new \InvalidArgumentException("Unknown navigation component [{$component}]."),
        };

        if (! Schema::hasTable('store_navigation_state')) {
            return;
        }

        DB::table('store_navigation_state')->upsert([
            [
                'store_id' => $store->id,
                'menu_version' => 0,
                'permission_version' => 0,
                'module_state_version' => 0,
                'updated_at' => now(),
            ],
        ], ['store_id'], ['updated_at']);

        DB::table('store_navigation_state')
            ->where('store_id', $store->id)
            ->increment($column, 1, ['updated_at' => now()]);
    }

    public function touchAll(string $component): void
    {
        if (! Schema::hasTable('store_navigation_state')) {
            return;
        }

        Store::query()->orderBy('id')->each(function (Store $store) use ($component): void {
            $this->touch($store, $component);
        });
    }
}
