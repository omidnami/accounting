<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\AccountPack;
use App\Models\Store;
use App\Services\Accounting\AccountPackSettingsService;
use App\Services\Accounting\AccountPackUpgradeService;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class AccountPackSettingsController extends Controller
{
    public function edit(
        Request $request,
        AccountPackSettingsService $settings,
        AccountPackUpgradeService $upgrade,
    ): Response {
        abort_unless($request->user()?->canManageStoreSettings(), 403);

        $store = $this->mainStore();
        $overview = $settings->overview($store);
        $pack = AccountPack::query()
            ->where('code', $overview['pack']['code'] ?? 'BASE_IR')
            ->where('version', $overview['pack']['version'] ?? '2.0.0')
            ->first();

        return Inertia::render('settings/AccountPack', [
            ...$overview,
            'parity' => $pack === null ? null : $upgrade->parity($store, $pack),
        ]);
    }

    public function update(
        Request $request,
        AccountPackSettingsService $settings,
    ): RedirectResponse {
        abort_unless($request->user()?->canManageStoreSettings(), 403);

        $validated = $request->validate([
            'mappings' => ['required', 'array'],
            'mappings.*' => ['required', 'integer'],
        ]);

        $store = $this->mainStore();

        try {
            foreach ($validated['mappings'] as $mappingKey => $accountId) {
                $settings->updateMapping(
                    $store,
                    (string) $mappingKey,
                    (int) $accountId,
                    $request->user(),
                );
            }
        } catch (DomainException $exception) {
            throw ValidationException::withMessages([
                'mappings' => $exception->getMessage(),
            ]);
        }

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => 'نگاشت حساب‌ها ذخیره شد.',
        ]);

        return to_route('account-pack.edit');
    }

    public function apply(
        Request $request,
        AccountPackSettingsService $settings,
        AccountPackUpgradeService $upgrade,
    ): RedirectResponse {
        abort_unless($request->user()?->canManageStoreSettings(), 403);

        $store = $this->mainStore();
        $overview = $settings->overview($store);

        if ($overview['pack'] === null) {
            throw ValidationException::withMessages(['pack' => 'بستهٔ حسابداری فعال پیدا نشد.']);
        }

        $pack = AccountPack::query()
            ->where('code', $overview['pack']['code'])
            ->where('version', $overview['pack']['version'])
            ->firstOrFail();

        try {
            $result = $upgrade->apply($store, $pack, $request->user());
        } catch (DomainException $exception) {
            throw ValidationException::withMessages(['pack' => $exception->getMessage()]);
        }

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => "{$result['created_accounts']} حساب و {$result['created_mappings']} نگاشت ایجاد شد.",
        ]);

        return to_route('account-pack.edit');
    }

    private function mainStore(): Store
    {
        return Store::query()->where('code', 'MAIN')->firstOrFail();
    }
}
