<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\UnitOfMeasure;
use App\Support\Digits;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class UnitSettingsController extends Controller
{
    public function edit(Request $request): Response
    {
        abort_unless($request->user()?->canManageStoreSettings(), 403);

        return Inertia::render('settings/Units', [
            'units' => UnitOfMeasure::query()
                ->withCount('productUnits')
                ->orderByDesc('is_active')
                ->orderBy('name')
                ->get()
                ->map(fn (UnitOfMeasure $unit): array => [
                    'id' => $unit->id,
                    'code' => $unit->code,
                    'name' => $unit->name,
                    'dimension' => $unit->dimension,
                    'precision' => $unit->precision,
                    'is_active' => $unit->is_active,
                    'usage_count' => $unit->product_units_count,
                ]),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        abort_unless($request->user()?->canManageStoreSettings(), 403);

        $validated = $request->validate([
            'code' => [
                'required',
                'string',
                'max:20',
                'regex:/^[A-Za-z0-9_]+$/',
                Rule::unique('units_of_measure', 'code'),
            ],
            'name' => [
                'required',
                'string',
                'max:50',
                Rule::unique('units_of_measure', 'name'),
            ],
            'dimension' => ['required', 'in:quantity,weight,volume,length,time,custom'],
            'precision' => ['required', 'integer', 'between:0,3'],
        ]);

        UnitOfMeasure::query()->create([
            ...$validated,
            'code' => mb_strtoupper(trim(Digits::toLatin($validated['code'])), 'UTF-8'),
            'name' => trim($validated['name']),
            'is_active' => true,
        ]);

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => 'واحد اندازه‌گیری جدید ثبت شد.',
        ]);

        return to_route('unit-settings.edit');
    }

    public function update(Request $request, UnitOfMeasure $unit): RedirectResponse
    {
        abort_unless($request->user()?->canManageStoreSettings(), 403);

        $validated = $request->validate([
            'name' => [
                'required',
                'string',
                'max:50',
                Rule::unique('units_of_measure', 'name')->ignore($unit->id),
            ],
            'precision' => ['required', 'integer', 'between:0,3'],
        ]);

        $unit->update([
            'name' => trim($validated['name']),
            'precision' => (int) $validated['precision'],
        ]);

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => 'واحد اندازه‌گیری ویرایش شد.',
        ]);

        return to_route('unit-settings.edit');
    }

    public function updateStatus(Request $request, UnitOfMeasure $unit): RedirectResponse
    {
        abort_unless($request->user()?->canManageStoreSettings(), 403);

        $validated = $request->validate([
            'is_active' => ['required', 'boolean'],
        ]);

        if (! (bool) $validated['is_active'] && $unit->productUnits()->exists()) {
            throw ValidationException::withMessages([
                'is_active' => 'این واحد در کالاها استفاده شده است و قابل غیرفعال‌سازی نیست.',
            ]);
        }

        try {
            $unit->update(['is_active' => (bool) $validated['is_active']]);
        } catch (DomainException $exception) {
            throw ValidationException::withMessages([
                'is_active' => $exception->getMessage(),
            ]);
        }

        return to_route('unit-settings.edit');
    }
}
