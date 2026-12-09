<?php

namespace App\Http\Middleware;

use App\Enums\BranchStatus;
use App\Models\Branch;
use App\Models\Store;
use App\Modules\ModuleManager;
use App\Modules\NavigationService;
use App\Modules\NavigationStateService;
use App\Services\Branches\BranchContextService;
use DomainException;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $store = Store::query()->where('code', 'MAIN')->first();
        $modules = app(ModuleManager::class);
        $enabledModules = $store === null
            ? []
            : array_keys(array_filter(
                $modules->catalog(),
                fn ($manifest, string $code): bool => $modules->enabled($code, $store),
                ARRAY_FILTER_USE_BOTH,
            ));
        $navigation = $store === null
            ? ['sidebar' => [], 'quick_actions' => [], 'settings' => []]
            : app(NavigationService::class)->forUser($store, $request->user());
        $branchContext = null;

        if ($store !== null && $request->user() !== null) {
            $user = $request->user();
            $currentBranch = null;

            try {
                $currentBranch = app(BranchContextService::class)->active($user, $store);
            } catch (DomainException) {
                $currentBranch = null;
            }

            $canSwitch = $user->getAttribute('role') !== null
                && $user->canSwitchBranches();
            $branchContext = [
                'current' => $currentBranch === null ? null : [
                    'id' => $currentBranch->id,
                    'code' => $currentBranch->code,
                    'name' => $currentBranch->name,
                ],
                'can_switch' => $canSwitch,
                'branches' => $canSwitch
                    ? Branch::query()
                        ->where('store_id', $store->id)
                        ->where('is_active', true)
                        ->where('lifecycle_status', BranchStatus::Active)
                        ->orderByDesc('is_default')
                        ->orderBy('name')
                        ->get(['id', 'code', 'name'])
                        ->map(fn (Branch $branch): array => [
                            'id' => $branch->id,
                            'code' => $branch->code,
                            'name' => $branch->name,
                        ])
                        ->values()
                        ->all()
                    : [],
            ];
        }

        $moduleUi = collect($navigation['quick_actions'])
            ->map(fn (array $item): array => [
                'module' => $item['module'],
                'title' => $item['label'],
                'href' => $item['href'],
                'icon' => $item['icon'],
                'roles' => [],
            ])
            ->values()
            ->all();

        return [
            ...parent::share($request),
            'enabled_modules' => $enabledModules,
            'module_navigation' => $navigation,
            'module_navigation_meta' => $store === null
                ? ['menu_version' => 0, 'permission_version' => 0, 'module_state_version' => 0]
                : app(NavigationStateService::class)->versions($store),
            'module_ui' => $moduleUi,
            'name' => config('app.name'),
            'branch_context' => $branchContext,
            'auth' => [
                'user' => $request->user(),
            ],
            'sidebarOpen' => ! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true',
        ];
    }
}
