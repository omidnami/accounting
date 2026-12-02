<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\DimensionValue;
use App\Models\Store;
use App\Services\Accounting\DimensionSettingsService;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class DimensionSettingsController extends Controller
{
    public function edit(
        Request $request,
        DimensionSettingsService $settings,
    ): Response {
        abort_unless($request->user()?->canManageStoreSettings(), 403);

        return Inertia::render('settings/Dimensions', [
            ...$settings->overview($this->mainStore()),
        ]);
    }

    public function store(
        Request $request,
        DimensionSettingsService $settings,
    ): RedirectResponse {
        abort_unless($request->user()?->canManageStoreSettings(), 403);

        $validated = $request->validate([
            'dimension_type_id' => ['required', 'integer'],
            'code' => ['required', 'string', 'max:80'],
            'name' => ['required', 'string', 'max:150'],
        ]);

        try {
            $settings->create(
                $this->mainStore(),
                (int) $validated['dimension_type_id'],
                (string) $validated['code'],
                (string) $validated['name'],
                $request->user(),
            );
        } catch (DomainException $exception) {
            throw ValidationException::withMessages(['code' => $exception->getMessage()]);
        }

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => 'مقدار تفصیلی ایجاد شد.',
        ]);

        return to_route('dimension-settings.edit');
    }

    public function update(
        Request $request,
        DimensionValue $dimensionValue,
        DimensionSettingsService $settings,
    ): RedirectResponse {
        abort_unless($request->user()?->canManageStoreSettings(), 403);

        $validated = $request->validate([
            'code' => ['required', 'string', 'max:80'],
            'name' => ['required', 'string', 'max:150'],
            'is_active' => ['required', 'boolean'],
        ]);

        try {
            $settings->update(
                $this->mainStore(),
                $dimensionValue,
                (string) $validated['code'],
                (string) $validated['name'],
                (bool) $validated['is_active'],
                $request->user(),
            );
        } catch (DomainException $exception) {
            throw ValidationException::withMessages(['code' => $exception->getMessage()]);
        }

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => 'مقدار تفصیلی به‌روزرسانی شد.',
        ]);

        return to_route('dimension-settings.edit');
    }

    public function updateRequirements(
        Request $request,
        DimensionSettingsService $settings,
    ): RedirectResponse {
        abort_unless($request->user()?->canManageStoreSettings(), 403);

        $validated = $request->validate([
            'requirements' => ['required', 'array'],
            'requirements.*.cost_center' => ['boolean'],
            'requirements.*.profit_center' => ['boolean'],
        ]);

        $settings->updateRequirements(
            $this->mainStore(),
            $validated['requirements'],
            $request->user(),
        );

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => 'الزامات تفصیلی ذخیره شد.',
        ]);

        return to_route('dimension-settings.edit');
    }

    public function destroy(
        Request $request,
        DimensionValue $dimensionValue,
        DimensionSettingsService $settings,
    ): RedirectResponse {
        abort_unless($request->user()?->canManageStoreSettings(), 403);

        try {
            $settings->delete($this->mainStore(), $dimensionValue, $request->user());
        } catch (DomainException $exception) {
            throw ValidationException::withMessages(['value' => $exception->getMessage()]);
        }

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => 'مقدار تفصیلی حذف شد.',
        ]);

        return to_route('dimension-settings.edit');
    }

    private function mainStore(): Store
    {
        return Store::query()->where('code', 'MAIN')->firstOrFail();
    }
}
