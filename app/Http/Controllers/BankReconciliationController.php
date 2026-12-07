<?php

namespace App\Http\Controllers;

use App\Enums\TreasuryAccountType;
use App\Http\Requests\BankStatementImportRequest;
use App\Http\Requests\BankStatementMatchRequest;
use App\Models\BankStatementImport;
use App\Models\BankStatementLine;
use App\Models\Branch;
use App\Models\JournalEntryLine;
use App\Models\Store;
use App\Models\TreasuryAccount;
use App\Services\Branches\BranchContextService;
use App\Services\Treasury\BankReconciliationService;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class BankReconciliationController extends Controller
{
    public function index(
        Request $request,
        BranchContextService $branches,
        BankReconciliationService $reconciliation,
    ): Response {
        abort_unless($request->user()?->canManageTreasury(), 403);

        $store = $this->mainStore();
        $branch = $branches->active($request->user(), $store);
        $accounts = $this->bankAccounts($store, $branch);

        if ($accounts->isEmpty()) {
            return Inertia::render('treasury/BankReconciliation', [
                'branch' => ['id' => $branch->id, 'name' => $branch->name],
                'accounts' => [],
                'selected_account_id' => null,
                'imports' => [],
                'selected_import_id' => null,
                'summary' => null,
                'statement_lines' => [],
            ]);
        }

        $requestedAccountId = $request->integer('account');
        $selectedAccount = $accounts->firstWhere('id', $requestedAccountId)
            ?? $accounts->first();
        $imports = BankStatementImport::query()
            ->withCount([
                'lines as lines_count',
                'lines as matched_count' => fn ($query) => $query->where('status', 'matched'),
                'lines as unmatched_count' => fn ($query) => $query->where('status', 'unmatched'),
            ])
            ->where('store_id', $store->id)
            ->where('branch_id', $branch->id)
            ->where('treasury_account_id', $selectedAccount->id)
            ->orderByDesc('period_end')
            ->orderByDesc('id')
            ->limit(20)
            ->get();
        $requestedImportId = $request->integer('import');
        $selectedImport = $imports->firstWhere('id', $requestedImportId)
            ?? $imports->first();
        $summary = $selectedImport === null
            ? null
            : $reconciliation->summary($selectedImport);
        $statementLines = $selectedImport === null
            ? collect()
            : $selectedImport->lines()
                ->with([
                    'matchedJournalEntryLine.journalEntry:id,entry_number,entry_date,description',
                    'matchedBy:id,name',
                ])
                ->get()
                ->map(fn (BankStatementLine $line): array => [
                    'id' => $line->id,
                    'line_number' => $line->line_number,
                    'transaction_date' => $line->transaction_date->toDateString(),
                    'description' => $line->description,
                    'reference' => $line->reference,
                    'debit' => $line->debit,
                    'credit' => $line->credit,
                    'status' => $line->status->value,
                    'match_type' => $line->match_type?->value,
                    'matched_entry' => $line->matchedJournalEntryLine === null
                        ? null
                        : [
                            'id' => $line->matchedJournalEntryLine->id,
                            'entry_number' => $line->matchedJournalEntryLine->journalEntry?->entry_number,
                            'entry_date' => $line->matchedJournalEntryLine->journalEntry?->entry_date->toDateString(),
                            'description' => $line->matchedJournalEntryLine->journalEntry?->description,
                        ],
                    'matched_by' => $line->matchedBy?->name,
                ]);

        return Inertia::render('treasury/BankReconciliation', [
            'branch' => ['id' => $branch->id, 'name' => $branch->name],
            'accounts' => $accounts->map(fn (TreasuryAccount $account): array => [
                'id' => $account->id,
                'code' => $account->code,
                'name' => $account->name,
                'type' => $account->type->value,
                'gl_account' => [
                    'code' => $account->glAccount->code,
                    'name' => $account->glAccount->name,
                ],
            ])->values(),
            'selected_account_id' => $selectedAccount->id,
            'imports' => $imports->map(fn (BankStatementImport $import): array => [
                'id' => $import->id,
                'file_name' => $import->file_name,
                'period_start' => $import->period_start->toDateString(),
                'period_end' => $import->period_end->toDateString(),
                'opening_balance' => $import->opening_balance,
                'closing_balance' => $import->closing_balance,
                'total_debit' => $import->total_debit,
                'total_credit' => $import->total_credit,
                'status' => $import->status,
                'lines_count' => $import->lines_count,
                'matched_count' => $import->matched_count,
                'unmatched_count' => $import->unmatched_count,
            ])->values(),
            'selected_import_id' => $selectedImport?->id,
            'summary' => $summary,
            'statement_lines' => $statementLines,
        ]);
    }

    public function import(
        BankStatementImportRequest $request,
        BankReconciliationService $reconciliation,
        BranchContextService $branches,
    ): RedirectResponse {
        $store = $this->mainStore();
        $branch = $branches->active($request->user(), $store);
        $validated = $request->validated();
        $account = TreasuryAccount::query()
            ->whereKey((int) $validated['treasury_account_id'])
            ->where('store_id', $store->id)
            ->where('branch_id', $branch->id)
            ->firstOrFail();

        try {
            $import = $reconciliation->importStatement(
                $store,
                $branch,
                $account,
                $request->file('file'),
                $validated['opening_balance'] ?? null,
                $validated['closing_balance'] ?? null,
                $request->user(),
            );
        } catch (DomainException $exception) {
            throw ValidationException::withMessages(['file' => $exception->getMessage()]);
        }

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => "صورتحساب {$import->file_name} با موفقیت وارد شد.",
        ]);

        return to_route('bank-reconciliation.index', [
            'account' => $account->id,
            'import' => $import->id,
        ]);
    }

    public function autoMatch(
        Request $request,
        BankStatementImport $bankStatementImport,
        BankReconciliationService $reconciliation,
        BranchContextService $branches,
    ): RedirectResponse {
        abort_unless($request->user()?->canManageTreasury(), 403);
        $store = $this->mainStore();
        $branch = $branches->active($request->user(), $store);
        $this->assertImportScope($bankStatementImport, $store, $branch);
        $count = $reconciliation->autoMatch($bankStatementImport, $request->user());

        Inertia::flash('toast', [
            'type' => $count > 0 ? 'success' : 'info',
            'message' => $count > 0
                ? "{$count} ردیف به‌صورت خودکار تطبیق شد."
                : 'ردیف جدیدی برای تطبیق خودکار پیدا نشد.',
        ]);

        return to_route('bank-reconciliation.index', [
            'account' => $bankStatementImport->treasury_account_id,
            'import' => $bankStatementImport->id,
        ]);
    }

    public function match(
        BankStatementMatchRequest $request,
        BankReconciliationService $reconciliation,
    ): RedirectResponse {
        $store = $this->mainStore();
        $branch = $this->activeBranchFor($request);
        $validated = $request->validated();
        $line = BankStatementLine::query()->findOrFail((int) $validated['statement_line_id']);
        $import = $line->import()->firstOrFail();
        $this->assertImportScope($import, $store, $branch);
        $entryLine = JournalEntryLine::query()->findOrFail((int) $validated['journal_entry_line_id']);

        try {
            $reconciliation->manualMatch($line, $entryLine, $request->user());
        } catch (DomainException $exception) {
            throw ValidationException::withMessages(['match' => $exception->getMessage()]);
        }

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => 'ردیف صورتحساب با خط دفتر کل تطبیق شد.',
        ]);

        return to_route('bank-reconciliation.index', [
            'account' => $import->treasury_account_id,
            'import' => $import->id,
        ]);
    }

    /**
     * @return Collection<int, TreasuryAccount>
     */
    private function bankAccounts(Store $store, Branch $branch): Collection
    {
        return TreasuryAccount::query()
            ->with('glAccount:id,code,name')
            ->where('store_id', $store->id)
            ->where('branch_id', $branch->id)
            ->where('is_active', true)
            ->whereIn('type', [TreasuryAccountType::Bank, TreasuryAccountType::Card])
            ->orderByDesc('is_default')
            ->orderBy('name')
            ->get();
    }

    private function assertImportScope(
        BankStatementImport $import,
        Store $store,
        Branch $branch,
    ): void {
        abort_unless(
            (int) $import->store_id === (int) $store->id
            && (int) $import->branch_id === (int) $branch->id,
            404,
        );
    }

    private function activeBranchFor(Request $request): Branch
    {
        return app(BranchContextService::class)->active($request->user(), $this->mainStore());
    }

    private function mainStore(): Store
    {
        return Store::query()->where('code', 'MAIN')->firstOrFail();
    }
}
