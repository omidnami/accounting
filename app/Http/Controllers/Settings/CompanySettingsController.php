<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\Store;
use App\Services\Settings\StoreSettingsService;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CompanySettingsController extends Controller
{
    public function edit(
        Request $request,
        StoreSettingsService $settings,
    ): Response {
        abort_unless($request->user()?->canManageStoreSettings(), 403);

        return Inertia::render('settings/Company', $settings->overview($this->mainStore()));
    }

    public function update(
        Request $request,
        StoreSettingsService $settings,
    ): RedirectResponse {
        abort_unless($request->user()?->canManageStoreSettings(), 403);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'legal_name' => ['nullable', 'string', 'max:180'],
            'phone' => ['nullable', 'string', 'max:30'],
            'email' => ['nullable', 'email', 'max:255'],
            'national_id' => ['nullable', 'string', 'max:20'],
            'tax_id' => ['nullable', 'string', 'max:30'],
            'address' => ['nullable', 'string', 'max:1000'],
            'timezone' => ['required', 'timezone'],
            'logo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048', 'dimensions:max_width=4096,max_height=4096'],
            'remove_logo' => ['sometimes', 'boolean'],
        ]);

        try {
            $settings->update($this->mainStore(), $validated);
        } catch (DomainException $exception) {
            throw ValidationException::withMessages(['company' => $exception->getMessage()]);
        }

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => 'اطلاعات مجموعه ذخیره شد.',
        ]);

        return to_route('company-settings.edit');
    }

    public function logo(Request $request): StreamedResponse
    {
        abort_unless($request->user() !== null, 403);

        $store = $this->mainStore();
        abort_if(
            $store->logo_path === null
            || ! Storage::disk('local')->exists($store->logo_path),
            404,
        );

        return Storage::disk('local')->response($store->logo_path, headers: [
            'Cache-Control' => 'private, max-age=86400',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function mainStore(): Store
    {
        return Store::query()->where('code', 'MAIN')->firstOrFail();
    }
}
