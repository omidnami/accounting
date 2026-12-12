<?php

namespace App\Http\Controllers;

use App\Models\Store;
use App\Services\Reporting\ReconciliationService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class ReconciliationController extends Controller
{
    public function __invoke(Request $request, ReconciliationService $reconciliation): Response
    {
        abort_unless($request->user()?->canViewFinancialReports(), 403);
        $store = Store::query()->where('code', 'MAIN')->firstOrFail();
        $validated = $request->validate([
            'as_of' => ['nullable', 'date'],
        ]);

        return Inertia::render('reports/Reconciliation', [
            'report' => $reconciliation->report(
                $store,
                (string) ($validated['as_of'] ?? now()->toDateString()),
            ),
            'filters' => [
                'as_of' => (string) ($validated['as_of'] ?? now()->toDateString()),
            ],
        ]);
    }
}
