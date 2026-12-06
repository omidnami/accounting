<?php

namespace App\Modules;

use App\Models\Module;
use App\Models\ModuleDependency;
use App\Models\ModuleVersion;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class ModuleCatalogSynchronizer
{
    public function __construct(
        private readonly ModuleRegistry $registry,
        private readonly PermissionSynchronizer $permissions,
        private readonly NavigationSynchronizer $navigation,
    ) {}

    /**
     * @return array{synced: array<int, string>, unchanged: array<int, string>, deactivated: array<int, string>}
     */
    public function sync(?string $module = null, bool $dryRun = false): array
    {
        $manifests = $this->registry->all();

        if ($module !== null) {
            $this->registry->get($module);
            $manifests = [$module => $manifests[$module]];
        }

        $synced = [];
        $unchanged = [];
        $now = now();

        foreach ($manifests as $code => $manifest) {
            $record = Module::query()->where('code', $code)->first();
            $version = $record === null
                ? null
                : ModuleVersion::query()
                    ->where('module_id', $record->id)
                    ->where('version', $manifest->version)
                    ->first();

            if ($version !== null) {
                if (! hash_equals($version->manifest_hash, $manifest->manifestHash())) {
                    throw new RuntimeException(
                        "Manifest hash mismatch for [{$code}@{$manifest->version}]. Bump the module version.",
                    );
                }

                if (! $dryRun && ($version->provider_class !== $manifest->provider
                    || $version->manifest_json !== $this->manifestArray($manifest))) {
                    throw new RuntimeException(
                        "Module [{$code}@{$manifest->version}] is immutable. Bump the module version.",
                    );
                }

                $unchanged[] = $code;

                continue;
            }

            if ($dryRun) {
                $synced[] = $code;

                continue;
            }

            DB::transaction(function () use ($code, $manifest, $now): void {
                $record = Module::query()->updateOrCreate(
                    ['code' => $code],
                    [
                        'label' => $manifest->label,
                        'is_core' => $manifest->isCore,
                        'is_active' => true,
                        'source_key' => 'deployment',
                    ],
                );

                $version = ModuleVersion::query()->create([
                    'module_id' => $record->id,
                    'version' => $manifest->version,
                    'provider_class' => $manifest->provider,
                    'core_constraint' => $this->coreConstraint($manifest),
                    'manifest_json' => $this->manifestArray($manifest),
                    'manifest_hash' => $manifest->manifestHash(),
                    'released_at' => $now,
                ]);

                foreach ($manifest->dependencies as $dependency) {
                    ModuleDependency::query()->create([
                        'module_version_id' => $version->id,
                        'dependency_module_code' => $dependency['code'],
                        'version_constraint' => $dependency['constraint'],
                        'required' => true,
                    ]);
                }

                $record->update(['current_version_id' => $version->id]);
            });

            $synced[] = $code;
        }

        if (! $dryRun) {
            $this->permissions->sync($module);
            $this->navigation->sync($module);
        }

        $deactivated = [];

        if ($module === null && ! $dryRun) {
            $known = array_keys($manifests);
            $deactivated = Module::query()
                ->whereNotIn('code', $known)
                ->where('is_active', true)
                ->pluck('code')
                ->all();

            Module::query()
                ->whereNotIn('code', $known)
                ->update(['is_active' => false, 'current_version_id' => null]);
        }

        return [
            'synced' => $synced,
            'unchanged' => $unchanged,
            'deactivated' => $deactivated,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function manifestArray(ModuleManifest $manifest): array
    {
        return [
            'code' => $manifest->name,
            'label' => $manifest->label,
            'version' => $manifest->version,
            'profiles' => $manifest->profiles,
            'provider' => $manifest->provider,
            'is_core' => $manifest->isCore,
            'dependencies' => $manifest->dependencies,
            'permissions' => $manifest->permissions,
            'ui' => $manifest->ui,
            'menu_items' => $manifest->menuItems,
            'migrations' => $manifest->migrations,
            'events' => $manifest->events,
            'settings_schema' => $manifest->settingsSchema,
        ];
    }

    private function coreConstraint(ModuleManifest $manifest): string
    {
        foreach ($manifest->dependencies as $dependency) {
            if ($dependency['code'] === 'core') {
                return $dependency['constraint'];
            }
        }

        return '*';
    }
}
