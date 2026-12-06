<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\Module;
use App\Models\Store;
use App\Models\StoreModule;
use App\Modules\ModuleCatalogSynchronizer;
use App\Modules\ModuleLifecycleService;
use App\Modules\ModuleManager;
use App\Modules\ModuleRegistry;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class ModuleSettingsController extends Controller
{
    public function __construct(
        private readonly ModuleRegistry $registry,
        private readonly ModuleCatalogSynchronizer $catalog,
        private readonly ModuleLifecycleService $lifecycle,
        private readonly ModuleManager $modules,
    ) {}

    public function edit(Request $request): Response
    {
        abort_unless($request->user()?->canManageStoreSettings(), 403);

        $store = $this->mainStore();
        $this->catalog->sync();

        $records = Module::query()->get()->keyBy('code');
        $storeModules = StoreModule::query()
            ->where('store_id', $store->id)
            ->get()
            ->keyBy('module');

        return Inertia::render('settings/Modules', [
            'modules' => collect($this->registry->all())
                ->map(function ($manifest, string $code) use ($records, $storeModules, $store): array {
                    $record = $records->get($code);
                    $storeModule = $storeModules->get($code);

                    return [
                        'code' => $code,
                        'label' => $manifest->label,
                        'version' => $manifest->version,
                        'provider' => $manifest->provider,
                        'is_core' => $manifest->isCore,
                        'profiles' => $manifest->profiles,
                        'dependencies' => $manifest->dependencies,
                        'catalog_active' => $record !== null && $record->is_active,
                        'status' => $manifest->isCore
                            ? 'enabled'
                            : ($storeModule?->status->value ?? 'available'),
                        'enabled' => $this->modules->enabled($code, $store),
                        'installed_at' => $storeModule?->installed_at?->toDateTimeString(),
                        'enabled_at' => $storeModule?->enabled_at?->toDateTimeString(),
                        'last_error' => $storeModule?->last_error_message,
                    ];
                })
                ->values(),
        ]);
    }

    public function enable(Request $request, string $module): RedirectResponse
    {
        abort_unless($request->user()?->canManageStoreSettings(), 403);

        try {
            $this->lifecycle->enable($this->mainStore(), $module, $request->user());
        } catch (DomainException $exception) {
            return back()->withErrors(['module' => $exception->getMessage()]);
        }

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => 'ماژول فعال شد.',
        ]);

        return to_route('module-settings.edit');
    }

    public function disable(Request $request, string $module): RedirectResponse
    {
        abort_unless($request->user()?->canManageStoreSettings(), 403);

        try {
            $this->lifecycle->disable($this->mainStore(), $module, $request->user());
        } catch (DomainException $exception) {
            return back()->withErrors(['module' => $exception->getMessage()]);
        }

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => 'ماژول غیرفعال شد.',
        ]);

        return to_route('module-settings.edit');
    }

    private function mainStore(): Store
    {
        return Store::query()->where('code', 'MAIN')->firstOrFail();
    }
}
