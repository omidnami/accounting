<?php

namespace App\Http\Controllers;

use App\Enums\InventoryDirection;
use App\Enums\InventoryMovementType;
use App\Http\Requests\InventoryCardexRequest;
use App\Models\FiscalYear;
use App\Models\Store;
use App\Services\Branches\BranchContextService;
use App\Services\Reporting\ReportExportService;
use App\Support\ReportDateRange;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class ReportExportController extends Controller
{
    public function financial(
        Request $request,
        ReportExportService $exports,
        BranchContextService $branches,
    ): Response {
        abort_unless($request->user()?->canViewFinancialReports(), 403);
        $store = $this->mainStore();
        [$from, $to] = $this->dates($request, $store);
        $validated = $request->validate([
            'report' => [
                'required',
                Rule::in(['trial', 'income', 'balance', 'journal', 'ledger', 'general', 'cashflow']),
            ],
            'format' => ['nullable', Rule::in(['csv', 'xlsx', 'pdf'])],
            'account_id' => [
                'nullable',
                'integer',
                Rule::exists('accounts', 'id')->where('store_id', $store->id),
            ],
            'branch_scope' => ['nullable', 'string', 'in:active,all'],
        ]);
        $branchScope = ($validated['branch_scope'] ?? 'active') === 'all' ? 'all' : 'active';

        if ($branchScope === 'all' && ! $request->user()->canManageBranches()) {
            abort(403, 'خروجی تجمیعی همهٔ شعبه‌ها فقط برای مدیر مجاز است.');
        }

        $branchId = $branchScope === 'all'
            ? null
            : $branches->active($request->user(), $store)->id;
        $accountId = isset($validated['account_id']) ? (int) $validated['account_id'] : null;

        return $exports->financial(
            $store,
            $validated['report'],
            $from,
            $to,
            $branchId,
            $accountId,
            (string) ($validated['format'] ?? 'csv'),
        );
    }

    public function operations(
        Request $request,
        ReportExportService $exports,
        BranchContextService $branches,
    ): Response {
        abort_unless($request->user()?->canViewFinancialReports(), 403);
        $store = $this->mainStore();
        [$from, $to] = $this->dates($request, $store);
        $validated = $request->validate([
            'report' => [
                'required',
                Rule::in([
                    'statement',
                    'aging_receivable',
                    'aging_payable',
                    'sales_daily',
                    'sales_products',
                ]),
            ],
            'format' => ['nullable', Rule::in(['csv', 'xlsx', 'pdf'])],
            'party_id' => [
                'nullable',
                'integer',
                Rule::exists('parties', 'id')->where('store_id', $store->id),
            ],
            'branch_scope' => ['nullable', 'string', 'in:active,all'],
        ]);
        $branchScope = ($validated['branch_scope'] ?? 'active') === 'all' ? 'all' : 'active';

        if ($branchScope === 'all' && ! $request->user()->canManageBranches()) {
            abort(403, 'خروجی تجمیعی همهٔ شعبه‌ها فقط برای مدیر مجاز است.');
        }

        $branchId = $branchScope === 'all'
            ? null
            : $branches->active($request->user(), $store)->id;
        $partyId = isset($validated['party_id']) ? (int) $validated['party_id'] : null;

        return $exports->operations(
            $store,
            $validated['report'],
            $from,
            $to,
            $branchId,
            $partyId,
            (string) ($validated['format'] ?? 'csv'),
        );
    }

    public function cardex(
        InventoryCardexRequest $request,
        ReportExportService $exports,
    ): Response {
        $store = $this->mainStore();
        $validated = $request->validated();

        return $exports->cardex(
            $store,
            (int) $validated['product_id'],
            (int) $validated['warehouse_id'],
            $validated['from'],
            $validated['to'],
            isset($validated['movement_type'])
                ? InventoryMovementType::from($validated['movement_type'])
                : null,
            isset($validated['direction'])
                ? InventoryDirection::from($validated['direction'])
                : null,
            $request->user()->canViewInventoryCosts(),
            (string) ($request->validated('format') ?? 'csv'),
        );
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function dates(Request $request, Store $store): array
    {
        $validated = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
        ]);
        $fiscalYear = FiscalYear::query()
            ->where('store_id', $store->id)
            ->where('is_current', true)
            ->firstOrFail();
        $from = $validated['from'] ?? $fiscalYear->starts_on->toDateString();
        $to = $validated['to'] ?? $fiscalYear->ends_on->toDateString();

        try {
            $range = ReportDateRange::between($from, $to);
        } catch (\InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['to' => $exception->getMessage()]);
        }

        return [$range->from, $range->to];
    }

    private function mainStore(): Store
    {
        return Store::query()->where('code', 'MAIN')->firstOrFail();
    }
}
