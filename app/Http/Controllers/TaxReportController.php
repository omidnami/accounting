<?php

namespace App\Http\Controllers;

use App\Models\FiscalYear;
use App\Models\Store;
use App\Services\Branches\BranchContextService;
use App\Services\Reporting\TaxReportService;
use App\Support\ReportDateRange;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class TaxReportController extends Controller
{
    public function __invoke(
        Request $request,
        TaxReportService $taxes,
        BranchContextService $branches,
    ): Response {
        abort_unless($request->user()?->canViewFinancialReports(), 403);

        $store = Store::query()->where('code', 'MAIN')->firstOrFail();
        $fiscalYear = FiscalYear::query()
            ->where('store_id', $store->id)
            ->where('is_current', true)
            ->firstOrFail();
        $validated = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'direction' => ['nullable', Rule::in(['sales', 'purchase'])],
            'invoice_page' => ['nullable', 'integer', 'min:1'],
            'line_page' => ['nullable', 'integer', 'min:1'],
            'branch_scope' => ['nullable', 'string', 'in:active,all'],
        ]);
        $from = $validated['from'] ?? $fiscalYear->starts_on->toDateString();
        $to = $validated['to'] ?? $fiscalYear->ends_on->toDateString();

        try {
            $range = ReportDateRange::between($from, $to);
        } catch (\InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['to' => $exception->getMessage()]);
        }

        $branchScope = ($validated['branch_scope'] ?? 'active') === 'all' ? 'all' : 'active';

        if ($branchScope === 'all' && ! $request->user()->canManageBranches()) {
            abort(403, 'گزارش تجمیعی همهٔ شعبه‌ها فقط برای مدیر مجاز است.');
        }

        $allowedBranches = $branches->allowedBranches($request->user(), $store);
        $branch = $branches->active($request->user(), $store);
        $branchId = $branchScope === 'all' ? null : $branch->id;

        return Inertia::render('reports/Tax', [
            'filters' => [
                'from' => $range->from,
                'to' => $range->to,
                'direction' => $validated['direction'] ?? null,
                'branch_scope' => $branchScope,
                'active_branch_id' => $branch->id,
            ],
            'branch' => [
                'id' => $branch->id,
                'name' => $branch->name,
            ],
            'branches' => $allowedBranches->map(fn ($allowed): array => [
                'id' => $allowed->id,
                'name' => $allowed->name,
                'code' => $allowed->code,
            ])->values()->all(),
            'can_aggregate_branches' => $request->user()->canManageBranches(),
            'report' => $taxes->pageReport(
                $store->id,
                $range->from,
                $range->to,
                $branchId,
                $validated['direction'] ?? null,
                (int) ($validated['invoice_page'] ?? 1),
                (int) ($validated['line_page'] ?? 1),
            ),
        ]);
    }
}
