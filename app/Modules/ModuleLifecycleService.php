<?php

namespace App\Modules;

use App\Enums\ModuleStatus;
use App\Models\Module;
use App\Models\ModuleLifecycleEvent;
use App\Models\ModuleLifecycleOperation;
use App\Models\ModuleVersion;
use App\Models\Store;
use App\Models\StoreModule;
use App\Models\User;
use App\Services\Audit\AuditLogService;
use DomainException;
use Illuminate\Support\Facades\DB;
use Throwable;

class ModuleLifecycleService
{
    public function __construct(
        private readonly ModuleRegistry $registry,
        private readonly ModuleCatalogSynchronizer $catalog,
        private readonly ModuleMigrationRunner $migrations,
        private readonly AuditLogService $audit,
    ) {}

    public function install(
        Store $store,
        string $module,
        ?User $actor = null,
        ?string $idempotencyKey = null,
    ): void {
        $manifest = $this->registry->get($module);

        if ($manifest->isCore) {
            return;
        }

        $this->catalog->sync($module);
        [$record, $version] = $this->records($module, $manifest);
        $operation = $this->beginOperation($store, $record, 'install', $actor, $idempotencyKey);

        try {
            DB::transaction(function () use ($store, $manifest, $record, $version, $operation, $actor, $module): void {
                $row = $this->lockStoreModule($store, $module);
                $from = $row?->status?->value;

                if ($row?->status === ModuleStatus::Enabled) {
                    $this->finishOperation($operation, 'succeeded', $from, ModuleStatus::Enabled->value);

                    return;
                }

                $context = $this->context($store, $manifest, $row, $actor, 'install');
                $this->migrations->run($version);
                $this->registry->provider($module)?->install($context);
                $this->assertHealthy($module);

                $row ??= new StoreModule([
                    'store_id' => $store->id,
                    'module' => $module,
                ]);

                $row->fill([
                    'module_id' => $record->id,
                    'status' => ModuleStatus::Installed,
                    'enabled' => false,
                    'installed_module_version_id' => $version->id,
                    'installed_manifest_hash' => $manifest->manifestHash(),
                    'settings_json' => $row->settings_json ?? [],
                    'installed_at' => now(),
                    'disabled_at' => null,
                    'lock_version' => (int) $row->lock_version + 1,
                    'updated_by' => $actor?->id,
                    'last_error_code' => null,
                    'last_error_message' => null,
                ])->save();

                $this->finishOperation(
                    $operation,
                    'succeeded',
                    $from,
                    ModuleStatus::Installed->value,
                );
                $this->recordEvent($operation, $store, $record, 'module.installed', $from, ModuleStatus::Installed->value, $actor);
                $this->audit->record('module_installed', $store, [], [
                    'module' => $module,
                    'version' => $version->version,
                ]);
            }, attempts: 3);
        } catch (Throwable $exception) {
            $this->markFailed($store, $record, $operation, $exception, $actor);

            throw $exception;
        }
    }

    public function enable(
        Store $store,
        string $module,
        ?User $actor = null,
        ?string $idempotencyKey = null,
    ): void {
        $manifest = $this->registry->get($module);

        if ($manifest->isCore) {
            return;
        }

        $this->catalog->sync($module);
        [$record, $version] = $this->records($module, $manifest);

        if (! StoreModule::query()
            ->where('store_id', $store->id)
            ->where('module', $module)
            ->exists()) {
            $this->install($store, $module, $actor, $idempotencyKey);
        }

        $operation = $this->beginOperation($store, $record, 'enable', $actor, $idempotencyKey);

        try {
            DB::transaction(function () use ($store, $manifest, $record, $version, $operation, $actor, $module): void {
                $row = $this->lockStoreModule($store, $module)
                    ?? throw new DomainException('MODULE_NOT_INSTALLED');

                if ($row->status === ModuleStatus::Enabled) {
                    $this->finishOperation($operation, 'succeeded', $row->status->value, $row->status->value);

                    return;
                }

                if ($row->installed_module_version_id !== null
                    && (int) $row->installed_module_version_id !== (int) $version->id) {
                    throw new DomainException('VERSION_MISMATCH: run module upgrade before enable.');
                }

                $this->assertDependenciesEnabled($store, $manifest);
                $context = $this->context($store, $manifest, $row, $actor, 'enable');
                $this->registry->provider($module)?->enable($context);
                $this->assertHealthy($module);

                $from = $row->status->value;
                $row->fill([
                    'status' => ModuleStatus::Enabled,
                    'enabled' => true,
                    'module_id' => $record->id,
                    'installed_module_version_id' => $version->id,
                    'installed_manifest_hash' => $manifest->manifestHash(),
                    'enabled_at' => now(),
                    'disabled_at' => null,
                    'lock_version' => (int) $row->lock_version + 1,
                    'updated_by' => $actor?->id,
                    'last_error_code' => null,
                    'last_error_message' => null,
                ])->save();

                $this->finishOperation($operation, 'succeeded', $from, ModuleStatus::Enabled->value);
                $this->recordEvent($operation, $store, $record, 'module.enabled', $from, ModuleStatus::Enabled->value, $actor);
                $this->audit->record('module_enabled', $store, [], [
                    'module' => $module,
                    'version' => $version->version,
                ]);
            }, attempts: 3);
        } catch (Throwable $exception) {
            $this->markFailed($store, $record, $operation, $exception, $actor);

            throw $exception;
        }
    }

    public function disable(
        Store $store,
        string $module,
        ?User $actor = null,
        ?string $idempotencyKey = null,
    ): void {
        $manifest = $this->registry->get($module);

        if ($manifest->isCore) {
            throw new DomainException('TRANSITION_NOT_ALLOWED: core module cannot be disabled.');
        }

        $this->catalog->sync($module);
        [$record] = $this->records($module, $manifest);
        $operation = $this->beginOperation($store, $record, 'disable', $actor, $idempotencyKey);

        try {
            DB::transaction(function () use ($store, $manifest, $record, $operation, $actor, $module): void {
                $row = $this->lockStoreModule($store, $module);

                if ($row !== null && $row->status === ModuleStatus::Disabled) {
                    $this->finishOperation($operation, 'succeeded', $row->status->value, ModuleStatus::Disabled->value);

                    return;
                }

                $this->assertNoEnabledDependents($store, $module);
                $context = $this->context($store, $manifest, $row, $actor, 'disable');
                $this->registry->provider($module)?->disable($context);

                $from = $row?->status?->value;
                $row ??= new StoreModule([
                    'store_id' => $store->id,
                    'module' => $module,
                    'module_id' => $record->id,
                ]);
                $row->fill([
                    'status' => ModuleStatus::Disabled,
                    'enabled' => false,
                    'disabled_at' => now(),
                    'lock_version' => (int) $row->lock_version + 1,
                    'updated_by' => $actor?->id,
                    'last_error_code' => null,
                    'last_error_message' => null,
                ])->save();

                $this->finishOperation($operation, 'succeeded', $from, ModuleStatus::Disabled->value);
                $this->recordEvent($operation, $store, $record, 'module.disabled', $from, ModuleStatus::Disabled->value, $actor);
                $this->audit->record('module_disabled', $store, [], ['module' => $module]);
            }, attempts: 3);
        } catch (Throwable $exception) {
            $this->markFailed($store, $record, $operation, $exception, $actor);

            throw $exception;
        }
    }

    public function upgrade(
        Store $store,
        string $module,
        ?User $actor = null,
    ): void {
        $manifest = $this->registry->get($module);

        if ($manifest->isCore) {
            return;
        }

        $this->catalog->sync($module);
        [$record, $version] = $this->records($module, $manifest);
        $operation = $this->beginOperation($store, $record, 'upgrade', $actor, null);

        try {
            DB::transaction(function () use ($store, $manifest, $record, $version, $operation, $actor, $module): void {
                $row = $this->lockStoreModule($store, $module)
                    ?? throw new DomainException('MODULE_NOT_INSTALLED');
                $from = $row->status;

                if ((int) $row->installed_module_version_id === (int) $version->id) {
                    $this->finishOperation($operation, 'succeeded', $from->value, $from->value);

                    return;
                }

                $context = $this->context($store, $manifest, $row, $actor, 'upgrade');
                $this->migrations->run($version);
                $this->registry->provider($module)?->upgrade($context);
                $this->assertHealthy($module);

                $row->fill([
                    'status' => $from === ModuleStatus::Enabled
                        ? ModuleStatus::Enabled
                        : ModuleStatus::Installed,
                    'installed_module_version_id' => $version->id,
                    'installed_manifest_hash' => $manifest->manifestHash(),
                    'lock_version' => (int) $row->lock_version + 1,
                    'updated_by' => $actor?->id,
                ])->save();

                $this->finishOperation($operation, 'succeeded', $from->value, $row->status->value);
                $this->recordEvent($operation, $store, $record, 'module.upgraded', $from->value, $row->status->value, $actor);
                $this->audit->record('module_upgraded', $store, [], [
                    'module' => $module,
                    'version' => $version->version,
                ]);
            }, attempts: 3);
        } catch (Throwable $exception) {
            $this->markFailed($store, $record, $operation, $exception, $actor);

            throw $exception;
        }
    }

    /**
     * @return array{0: Module, 1: ModuleVersion}
     */
    private function records(string $code, ModuleManifest $manifest): array
    {
        $record = Module::query()->where('code', $code)->firstOrFail();
        $version = ModuleVersion::query()
            ->where('module_id', $record->id)
            ->where('version', $manifest->version)
            ->firstOrFail();

        return [$record, $version];
    }

    private function lockStoreModule(Store $store, string $code): ?StoreModule
    {
        return StoreModule::query()
            ->where('store_id', $store->id)
            ->where('module', $code)
            ->lockForUpdate()
            ->first();
    }

    private function beginOperation(
        Store $store,
        Module $module,
        string $operation,
        ?User $actor,
        ?string $idempotencyKey,
    ): ModuleLifecycleOperation {
        return ModuleLifecycleOperation::query()->create([
            'store_id' => $store->id,
            'module_id' => $module->id,
            'operation' => $operation,
            'status' => 'pending',
            'idempotency_key' => $idempotencyKey,
            'actor_id' => $actor?->id,
            'started_at' => now(),
        ]);
    }

    private function finishOperation(
        ModuleLifecycleOperation $operation,
        string $status,
        ?string $from,
        ?string $to,
    ): void {
        $operation->forceFill([
            'status' => $status,
            'from_status' => $from,
            'to_status' => $to,
            'finished_at' => now(),
        ])->save();
    }

    private function recordEvent(
        ModuleLifecycleOperation $operation,
        Store $store,
        Module $module,
        string $event,
        ?string $from,
        ?string $to,
        ?User $actor,
    ): void {
        ModuleLifecycleEvent::query()->create([
            'operation_id' => $operation->id,
            'store_id' => $store->id,
            'module_id' => $module->id,
            'event' => $event,
            'from_status' => $from,
            'to_status' => $to,
            'actor_id' => $actor?->id,
            'created_at' => now(),
        ]);

        app(NavigationStateService::class)->touch($store, 'module');
    }

    private function markFailed(
        Store $store,
        Module $record,
        ModuleLifecycleOperation $operation,
        Throwable $exception,
        ?User $actor,
    ): void {
        DB::transaction(function () use ($store, $record, $operation, $exception, $actor): void {
            $this->finishOperation($operation, 'failed', $operation->from_status, $operation->to_status);
            $operation->forceFill([
                'error_code' => 'LIFECYCLE_FAILED',
                'error_message' => $exception->getMessage(),
            ])->save();

            $row = $this->lockStoreModule($store, $record->code);

            if ($row !== null) {
                $row->forceFill([
                    'status' => ModuleStatus::Failed,
                    'enabled' => false,
                    'last_error_code' => 'LIFECYCLE_FAILED',
                    'last_error_message' => $exception->getMessage(),
                    'lock_version' => (int) $row->lock_version + 1,
                ])->save();
            }

            ModuleLifecycleEvent::query()->create([
                'operation_id' => $operation->id,
                'store_id' => $store->id,
                'module_id' => $record->id,
                'event' => 'module.lifecycle_failed',
                'from_status' => $operation->from_status,
                'to_status' => ModuleStatus::Failed->value,
                'actor_id' => $actor?->id,
                'reason' => $exception->getMessage(),
                'created_at' => now(),
            ]);
        });
    }

    private function context(
        Store $store,
        ModuleManifest $manifest,
        ?StoreModule $row,
        ?User $actor,
        string $operation,
    ): ModuleStoreContext {
        return new ModuleStoreContext(
            $store,
            $manifest,
            $row === null ? [] : (array) $row->settings_json,
            $actor,
            $operation,
        );
    }

    private function assertDependenciesEnabled(Store $store, ModuleManifest $manifest): void
    {
        foreach ($manifest->dependencies as $dependency) {
            $dependent = $this->registry->get($dependency['code']);

            if (! app(ModuleManager::class)->enabled($dependent->name, $store)) {
                throw new DomainException("DEPENDENCY_DISABLED: {$dependent->name}");
            }
        }
    }

    private function assertNoEnabledDependents(Store $store, string $module): void
    {
        foreach ($this->registry->all() as $candidate) {
            if ($candidate->name === $module) {
                continue;
            }

            foreach ($candidate->dependencies as $dependency) {
                if ($dependency['code'] === $module
                    && app(ModuleManager::class)->enabled($candidate->name, $store)) {
                    throw new DomainException("REVERSE_DEPENDENCY_BLOCKS: {$candidate->name}");
                }
            }
        }
    }

    private function assertHealthy(string $module): void
    {
        $health = $this->registry->provider($module)?->health();

        if ($health !== null && ! $health->healthy) {
            throw new DomainException('MODULE_QUARANTINED: '.$health->message);
        }
    }
}
