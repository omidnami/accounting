<?php

namespace App\Http\Controllers;

use App\Models\Store;
use App\Services\Reporting\GoodsInTransitReportService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class GoodsInTransitReportController extends Controller
{
    public function __invoke(Request $request, GoodsInTransitReportService $report): Response
    {
        abort_unless($request->user()?->canViewFinancialReports(), 403);
        $store = Store::query()->where('code', 'MAIN')->firstOrFail();
        $validated = $request->validate([
            'as_of' => ['nullable', 'date'],
        ]);
        $asOf = (string) ($validated['as_of'] ?? now()->toDateString());

        return Inertia::render('reports/GoodsInTransit', [
            'report' => $report->report($store, $asOf),
            'filters' => ['as_of' => $asOf],
        ]);
    }
}
