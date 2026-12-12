<?php

namespace App\Http\Controllers;

use App\Enums\AccountLevel;
use App\Models\Account;
use App\Models\DimensionType;
use App\Models\DimensionValue;
use App\Models\FiscalYear;
use App\Models\Store;
use App\Services\Branches\BranchContextService;
use App\Services\Reporting\AccountLedgerReportService;
use App\Services\Reporting\CashFlowReportService;
use App\Services\Reporting\DimensionSummaryReportService;
use App\Services\Reporting\FinancialStatementReportService;
use App\Services\Reporting\GeneralLedgerReportService;
use App\Services\Reporting\JournalReportService;
use App\Services\Reporting\TrialBalanceReportService;
use App\Support\ReportDateRange;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class FinancialReportsController extends Controller
{
    public function __invoke(
        Request $request,
        JournalReportService $journals,
        TrialBalanceReportService $trialBalance,
        FinancialStatementReportService $statements,
        AccountLedgerReportService $ledgers,
        GeneralLedgerReportService $generalLedger,
        CashFlowReportService $cashFlow,
        DimensionSummaryReportService $dimensionSummaries,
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
            'page' => ['nullable', 'integer', 'min:1'],
            'ledger_page' => ['nullable', 'integer', 'min:1'],
            'gl_page' => ['nullable', 'integer', 'min:1'],
            'account_id' => ['nullable', 'integer', 'exists:accounts,id'],
            'dimension_type_id' => ['nullable', 'integer', 'exists:dimension_types,id'],
            'dimension_value_id' => ['nullable', 'integer', 'exists:dimension_values,id'],
            'branch_scope' => ['nullable', 'string', 'in:active,all'],
        ]);
        $from = $validated['from'] ?? $fiscalYear->starts_on->toDateString();
        $to = $validated['to'] ?? $fiscalYear->ends_on->toDateString();

        try {
            $range = ReportDateRange::between($from, $to);
        } catch (\InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['to' => $exception->getMessage()]);
        }

        $from = $range->from;
        $to = $range->to;
        $branchScope = ($validated['branch_scope'] ?? 'active') === 'all' ? 'all' : 'active';

        if ($branchScope === 'all' && ! $request->user()->canManageBranches()) {
            abort(403, 'گزارش تجمیعی همهٔ شعبه‌ها فقط برای مدیر مجاز است.');
        }

        $allowedBranches = $branches->allowedBranches($request->user(), $store);
        $activeBranch = $branches->active($request->user(), $store);
        $branchId = $branchScope === 'all' ? null : $activeBranch->id;
        $dimensionTypeId = isset($validated['dimension_type_id']) ? (int) $validated['dimension_type_id'] : null;
        $dimensionValueId = isset($validated['dimension_value_id']) ? (int) $validated['dimension_value_id'] : null;

        if ($dimensionTypeId !== null && $dimensionValueId !== null) {
            $dimensionValue = DimensionValue::query()
                ->whereKey($dimensionValueId)
                ->where('dimension_type_id', $dimensionTypeId)
                ->where('store_id', $store->id)
                ->where('is_active', true)
                ->first();

            if (! $dimensionValue) {
                abort(422, 'مقدار تفصیلی انتخاب‌شده معتبر نیست.');
            }
        } else {
            $dimensionTypeId = null;
            $dimensionValueId = null;
        }

        $dimensionTypes = DimensionType::query()
            ->whereIn('code', ['project', 'cost_center', 'profit_center'])
            ->where('is_active', true)
            ->orderBy('code')
            ->get()
            ->map(fn (DimensionType $type): array => [
                'id' => $type->id,
                'code' => $type->code,
                'name' => $type->name,
                'values' => DimensionValue::query()
                    ->where('dimension_type_id', $type->id)
                    ->where('store_id', $store->id)
                    ->where('is_active', true)
                    ->orderBy('code')
                    ->get(['id', 'code', 'name'])
                    ->map(fn (DimensionValue $value): array => [
                        'id' => $value->id,
                        'code' => $value->code,
                        'name' => $value->name,
                    ])
                    ->all(),
            ])
            ->values()
            ->all();
        $accounts = Account::query()
            ->where('store_id', $store->id)
            ->where('level', AccountLevel::Subsidiary)
            ->orderByDesc('is_active')
            ->orderBy('code')
            ->get(['id', 'store_id', 'code', 'name', 'is_active']);
        $account = $accounts->firstWhere(
            'id',
            isset($validated['account_id']) ? (int) $validated['account_id'] : $accounts->first()?->id,
        );

        if ($account === null && isset($validated['account_id'])) {
            abort(422, 'حساب انتخاب‌شده متعلق به فروشگاه یا فعال نیست.');
        }

        return Inertia::render('reports/Index', [
            'filters' => [
                'from' => $from,
                'to' => $to,
                'account_id' => $account?->id,
                'dimension_type_id' => $dimensionTypeId,
                'dimension_value_id' => $dimensionValueId,
                'branch_scope' => $branchScope,
                'active_branch_id' => $activeBranch->id,
            ],
            'branches' => $allowedBranches->map(fn ($branch): array => [
                'id' => $branch->id,
                'name' => $branch->name,
                'code' => $branch->code,
            ])->values()->all(),
            'can_aggregate_branches' => $request->user()->canManageBranches(),
            'accounts' => $accounts,
            'dimensionTypes' => $dimensionTypes,
            'trialBalance' => $trialBalance->report($store->id, $from, $to, $branchId, $dimensionTypeId, $dimensionValueId),
            'incomeStatement' => $statements->incomeStatement($store->id, $from, $to, $branchId),
            'balanceSheet' => $statements->balanceSheet($store->id, $to, $branchId),
            'accountLedger' => $account
                ? $ledgers->pageReport(
                    $account, $store->id, $from, $to, $branchId,
                    (int) ($validated['ledger_page'] ?? 1),
                    $dimensionTypeId,
                    $dimensionValueId,
                )
                : null,
            'generalLedger' => $generalLedger->pageReport(
                $store->id,
                $from,
                $to,
                $branchId,
                (int) ($validated['gl_page'] ?? 1),
            ),
            'cashFlow' => $cashFlow->report($store->id, $from, $to, $branchId),
            'dimensionSummaries' => [
                'cost_center' => $dimensionSummaries->report($store, $from, $to, $branchId, 'cost_center'),
                'profit_center' => $dimensionSummaries->report($store, $from, $to, $branchId, 'profit_center'),
            ],
            'journal' => $journals->paginate(
                $store->id,
                $from,
                $to,
                $branchId,
                15,
                (int) ($validated['page'] ?? 1),
            ),
        ]);
    }
}
