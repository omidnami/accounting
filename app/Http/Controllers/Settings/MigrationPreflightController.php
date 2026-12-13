<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\Store;
use App\Services\Reporting\MigrationPreflightService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class MigrationPreflightController extends Controller
{
    public function index(Request $request, MigrationPreflightService $preflight): Response
    {
        abort_unless($request->user()?->canManageStoreSettings(), 403);
        $store = $this->mainStore();
        $validated = $request->validate([
            'as_of' => ['nullable', 'date'],
        ]);
        $asOf = (string) ($validated['as_of'] ?? now()->toDateString());

        return Inertia::render('settings/CutoverReadiness', [
            'report' => $preflight->report($store, $asOf),
            'filters' => ['as_of' => $asOf],
        ]);
    }

    public function export(Request $request, MigrationPreflightService $preflight): JsonResponse
    {
        abort_unless($request->user()?->canManageStoreSettings(), 403);
        $validated = $request->validate([
            'as_of' => ['nullable', 'date'],
        ]);
        $asOf = (string) ($validated['as_of'] ?? now()->toDateString());

        return response()
            ->json($preflight->report($this->mainStore(), $asOf), 200, [], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)
            ->header('Content-Disposition', 'attachment; filename="cutover-readiness-'.$asOf.'.json"');
    }

    private function mainStore(): Store
    {
        return Store::query()->where('code', 'MAIN')->firstOrFail();
    }
}
