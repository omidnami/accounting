<?php

namespace App\Http\Controllers;

use App\Http\Requests\ProductPriceImportRequest;
use App\Services\Products\ProductPriceUpdateService;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class ProductPriceUpdateController extends Controller
{
    public function create(Request $request): Response
    {
        abort_unless($request->user()?->canManageProducts(), 403);

        return Inertia::render('products/PriceUpdate');
    }

    public function preview(
        ProductPriceImportRequest $request,
        ProductPriceUpdateService $updates,
    ): JsonResponse {
        try {
            $analysis = $updates->preview($request->file('file'));
        } catch (DomainException $exception) {
            throw ValidationException::withMessages(['file' => $exception->getMessage()]);
        }

        return response()->json($analysis);
    }

    public function store(
        ProductPriceImportRequest $request,
        ProductPriceUpdateService $updates,
    ): RedirectResponse {
        try {
            $batch = $updates->update($request->file('file'), $request->user());
        } catch (DomainException $exception) {
            throw ValidationException::withMessages(['file' => $exception->getMessage()]);
        }

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => "قیمت {$batch->changed_count} کالا به‌روزرسانی شد.",
        ]);

        return to_route('products.index');
    }
}
