<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\Store;
use App\Services\Accounting\AccountPackSettingsService;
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
    ): Response {
        abort_unless($request->user()?->canManageStoreSettings(), 403);

        return Inertia::render('settings/AccountPack', [
            ...$settings->overview($this->mainStore()),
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

    private function mainStore(): Store
    {
        return Store::query()->where('code', 'MAIN')->firstOrFail();
    }
}
