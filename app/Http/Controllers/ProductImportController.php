<?php

namespace App\Http\Controllers;

use App\Http\Requests\ProductImportRequest;
use App\Services\Products\ProductImportService;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class ProductImportController extends Controller
{
    public function create(Request $request): Response
    {
        abort_unless($request->user()?->canManageProducts(), 403);

        return Inertia::render('products/Import');
    }

    public function preview(
        ProductImportRequest $request,
        ProductImportService $imports,
    ): JsonResponse {
        try {
            $analysis = $imports->preview($request->file('file'));
        } catch (DomainException $exception) {
            throw ValidationException::withMessages(['file' => $exception->getMessage()]);
        }

        return response()->json($analysis);
    }

    public function store(
        ProductImportRequest $request,
        ProductImportService $imports,
    ): RedirectResponse {
        try {
            $batch = $imports->import($request->file('file'), $request->user());
        } catch (DomainException $exception) {
            throw ValidationException::withMessages(['file' => $exception->getMessage()]);
        }

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => "{$batch->rows_count} کالا با موفقیت وارد شد.",
        ]);

        return to_route('products.index');
    }
}
