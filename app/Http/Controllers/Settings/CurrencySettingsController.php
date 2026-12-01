<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\Currency;
use App\Models\Store;
use App\Services\Accounting\CurrencySettingsService;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class CurrencySettingsController extends Controller
{
    public function edit(
        Request $request,
        CurrencySettingsService $settings,
    ): Response {
        abort_unless($request->user()?->canManageStoreSettings(), 403);

        $store = $this->mainStore();

        return Inertia::render('settings/Currency', [
            ...$settings->overview($store),
        ]);
    }

    public function storeCurrency(
        Request $request,
        CurrencySettingsService $settings,
    ): RedirectResponse {
        abort_unless($request->user()?->canManageStoreSettings(), 403);

        $validated = $request->validate([
            'code' => ['required', 'string', 'size:3', 'regex:/^[A-Za-z]{3}$/'],
            'name' => ['required', 'string', 'max:100'],
            'symbol' => ['nullable', 'string', 'max:10'],
            'precision' => ['nullable', 'integer', 'between:0,4'],
        ]);

        try {
            $settings->createCurrency($validated);
        } catch (DomainException $exception) {
            throw ValidationException::withMessages(['code' => $exception->getMessage()]);
        }

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => 'ارز جدید ثبت شد.',
        ]);

        return to_route('currency-settings.edit');
    }

    public function storeRate(
        Request $request,
        CurrencySettingsService $settings,
    ): RedirectResponse {
        abort_unless($request->user()?->canManageStoreSettings(), 403);

        $validated = $request->validate([
            'quote_currency_id' => [
                'required',
                'integer',
                Rule::exists('currencies', 'id')->where('is_active', true),
            ],
            'rate' => ['required', 'numeric', 'gt:0'],
            'effective_at' => ['required', 'date'],
            'source' => ['nullable', 'string', 'max:50'],
        ]);

        $quote = Currency::query()->findOrFail((int) $validated['quote_currency_id']);

        try {
            $settings->addRate(
                $this->mainStore(),
                $quote,
                $validated['rate'],
                (string) $validated['effective_at'],
                $validated['source'] ?? null,
            );
        } catch (DomainException $exception) {
            throw ValidationException::withMessages(['rate' => $exception->getMessage()]);
        }

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => 'نرخ تسعیر ثبت شد.',
        ]);

        return to_route('currency-settings.edit');
    }

    public function updateBase(
        Request $request,
        CurrencySettingsService $settings,
    ): RedirectResponse {
        abort_unless($request->user()?->canManageStoreSettings(), 403);

        $validated = $request->validate([
            'base_currency_id' => [
                'required',
                'integer',
                Rule::exists('currencies', 'id')->where('is_active', true),
            ],
        ]);

        try {
            $settings->changeBaseCurrency(
                $this->mainStore(),
                Currency::query()->findOrFail((int) $validated['base_currency_id']),
            );
        } catch (DomainException $exception) {
            throw ValidationException::withMessages([
                'base_currency_id' => $exception->getMessage(),
            ]);
        }

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => 'ارز پایه ذخیره شد.',
        ]);

        return to_route('currency-settings.edit');
    }

    private function mainStore(): Store
    {
        return Store::query()->where('code', 'MAIN')->firstOrFail();
    }
}
