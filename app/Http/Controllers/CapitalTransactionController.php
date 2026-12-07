<?php

namespace App\Http\Controllers;

use App\Enums\AccountLevel;
use App\Enums\AccountType;
use App\Http\Requests\CapitalTransactionRequest;
use App\Models\Account;
use App\Models\CapitalTransaction;
use App\Models\FiscalYear;
use App\Models\Party;
use App\Models\Store;
use App\Models\TreasuryAccount;
use App\Services\Branches\BranchContextService;
use App\Services\Treasury\CapitalTransactionService;
use App\Support\BusinessClock;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class CapitalTransactionController extends Controller
{
    public function index(
        Request $request,
        BranchContextService $branches,
        BusinessClock $clock,
    ): Response {
        abort_unless($request->user()?->canManageTreasury(), 403);

        $store = $this->mainStore();
        $branch = $branches->active($request->user(), $store);
        $fiscalYear = $this->currentFiscalYear($store);
        $date = max(
            $fiscalYear->starts_on->toDateString(),
            min($fiscalYear->ends_on->toDateString(), $clock->today($store)->toDateString()),
        );

        $treasuryAccounts = TreasuryAccount::query()
            ->with('glAccount:id,code,name')
            ->where('store_id', $store->id)
            ->where('branch_id', $branch->id)
            ->where('is_active', true)
            ->orderBy('type')
            ->orderByDesc('is_default')
            ->orderBy('name')
            ->get()
            ->map(fn (TreasuryAccount $account): array => [
                'id' => $account->id,
                'code' => $account->code,
                'name' => $account->name,
                'type' => $account->type->value,
                'gl_account' => [
                    'code' => $account->glAccount->code,
                    'name' => $account->glAccount->name,
                ],
            ])
            ->values();

        $assetAccounts = Account::query()
            ->where('store_id', $store->id)
            ->where('level', AccountLevel::Subsidiary)
            ->where('type', AccountType::Asset)
            ->where('is_active', true)
            ->where('requires_party', false)
            ->where('code', 'like', '12%')
            ->orderBy('code')
            ->get(['id', 'code', 'name'])
            ->map(fn (Account $account): array => [
                'id' => $account->id,
                'code' => $account->code,
                'name' => $account->name,
            ])
            ->values();

        $parties = Party::query()
            ->where('store_id', $store->id)
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'code', 'name'])
            ->map(fn (Party $party): array => [
                'id' => $party->id,
                'code' => $party->code,
                'name' => $party->name,
            ])
            ->values();

        $transactions = CapitalTransaction::query()
            ->with([
                'treasuryAccount:id,code,name',
                'assetAccount:id,code,name',
                'party:id,code,name',
                'journalEntry:id,entry_number',
            ])
            ->where('store_id', $store->id)
            ->where('branch_id', $branch->id)
            ->orderByDesc('transaction_date')
            ->orderByDesc('id')
            ->limit(40)
            ->get()
            ->map(fn (CapitalTransaction $transaction): array => [
                'id' => $transaction->id,
                'document_number' => $transaction->document_number,
                'transaction_date' => $transaction->transaction_date->toDateString(),
                'kind' => $transaction->kind->value,
                'settlement_type' => $transaction->settlement_type->value,
                'amount' => $transaction->amount,
                'reference' => $transaction->reference,
                'description' => $transaction->description,
                'entry_number' => $transaction->journalEntry?->entry_number,
                'treasury_name' => $transaction->treasuryAccount?->name,
                'asset_account' => $transaction->assetAccount === null
                    ? null
                    : [
                        'code' => $transaction->assetAccount->code,
                        'name' => $transaction->assetAccount->name,
                    ],
                'party_name' => $transaction->party?->name,
            ])
            ->values();

        return Inertia::render('treasury/Capital', [
            'defaults' => [
                'transaction_date' => $date,
                'submission_token' => (string) Str::uuid(),
            ],
            'fiscal_year' => [
                'title' => $fiscalYear->title,
                'starts_on' => $fiscalYear->starts_on->toDateString(),
                'ends_on' => $fiscalYear->ends_on->toDateString(),
            ],
            'branch' => ['id' => $branch->id, 'name' => $branch->name],
            'treasury_accounts' => $treasuryAccounts,
            'asset_accounts' => $assetAccounts,
            'parties' => $parties,
            'transactions' => $transactions,
        ]);
    }

    public function store(
        CapitalTransactionRequest $request,
        CapitalTransactionService $transactions,
        BranchContextService $branches,
    ): RedirectResponse {
        $store = $this->mainStore();
        $branch = $branches->active($request->user(), $store);
        $data = $request->validated();

        try {
            $transactions->post(
                $store,
                $branch,
                $data['transaction_date'],
                $data['kind'],
                $data['settlement_type'],
                isset($data['treasury_account_id']) ? (int) $data['treasury_account_id'] : null,
                isset($data['asset_account_id']) ? (int) $data['asset_account_id'] : null,
                isset($data['party_id']) ? (int) $data['party_id'] : null,
                $data['amount'],
                $data['reference'] ?? null,
                $data['description'] ?? null,
                $request->user(),
                $data['submission_token'],
            );
        } catch (DomainException $exception) {
            throw ValidationException::withMessages(['capital' => $exception->getMessage()]);
        }

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => 'سند سرمایه ثبت و سند حسابداری آن صادر شد.',
        ]);

        return to_route('capital-transactions.index');
    }

    private function mainStore(): Store
    {
        return Store::query()->where('code', 'MAIN')->firstOrFail();
    }

    private function currentFiscalYear(Store $store): FiscalYear
    {
        return FiscalYear::query()
            ->where('store_id', $store->id)
            ->where('is_current', true)
            ->firstOrFail();
    }
}
