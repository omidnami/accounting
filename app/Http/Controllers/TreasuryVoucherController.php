<?php

namespace App\Http\Controllers;

use App\Enums\AccountLevel;
use App\Enums\AccountType;
use App\Http\Requests\TreasuryVoucherRequest;
use App\Models\Account;
use App\Models\DimensionType;
use App\Models\DimensionValue;
use App\Models\FiscalYear;
use App\Models\Party;
use App\Models\Store;
use App\Models\TreasuryAccount;
use App\Models\TreasuryVoucher;
use App\Services\Branches\BranchContextService;
use App\Services\Treasury\TreasuryVoucherService;
use App\Support\BusinessClock;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class TreasuryVoucherController extends Controller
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

        $vouchers = TreasuryVoucher::query()
            ->with([
                'lines.account:id,code,name',
                'treasuryAccount:id,code,name',
                'party:id,code,name',
                'journalEntry:id,entry_number',
            ])
            ->where('store_id', $store->id)
            ->where('branch_id', $branch->id)
            ->orderByDesc('voucher_date')
            ->orderByDesc('id')
            ->limit(40)
            ->get()
            ->map(fn (TreasuryVoucher $voucher): array => [
                'id' => $voucher->id,
                'document_number' => $voucher->document_number,
                'voucher_date' => $voucher->voucher_date->toDateString(),
                'kind' => $voucher->kind->value,
                'settlement_type' => $voucher->settlement_type->value,
                'subtotal' => $voucher->subtotal,
                'tax_total' => $voucher->tax_total,
                'total' => $voucher->total,
                'reference' => $voucher->reference,
                'description' => $voucher->description,
                'entry_number' => $voucher->journalEntry?->entry_number,
                'treasury_name' => $voucher->treasuryAccount?->name,
                'party_name' => $voucher->party?->name,
                'lines_count' => $voucher->lines->count(),
                'account_names' => $voucher->lines
                    ->pluck('account.name')
                    ->filter()
                    ->unique()
                    ->values()
                    ->all(),
            ])
            ->values();

        return Inertia::render('treasury/Vouchers', [
            'defaults' => [
                'voucher_date' => $date,
                'submission_token' => (string) Str::uuid(),
            ],
            'fiscal_year' => [
                'title' => $fiscalYear->title,
                'starts_on' => $fiscalYear->starts_on->toDateString(),
                'ends_on' => $fiscalYear->ends_on->toDateString(),
            ],
            'branch' => ['id' => $branch->id, 'name' => $branch->name],
            'treasury_accounts' => $treasuryAccounts,
            'parties' => $parties,
            'expense_accounts' => $this->accountOptions($store, AccountType::Expense),
            'income_accounts' => $this->accountOptions($store, AccountType::Revenue),
            'cost_centers' => $this->dimensionOptions($store, 'cost_center'),
            'profit_centers' => $this->dimensionOptions($store, 'profit_center'),
            'vouchers' => $vouchers,
        ]);
    }

    public function store(
        TreasuryVoucherRequest $request,
        TreasuryVoucherService $vouchers,
        BranchContextService $branches,
    ): RedirectResponse {
        $store = $this->mainStore();
        $branch = $branches->active($request->user(), $store);
        $data = $request->validated();
        $rawLines = $data['lines'] ?? null;

        if (! is_array($rawLines)) {
            throw ValidationException::withMessages([
                'lines' => 'حداقل یک ردیف برای سند لازم است.',
            ]);
        }

        $lines = [];

        foreach ($rawLines as $line) {
            if (! is_array($line)) {
                continue;
            }

            $lines[] = [
                'account_id' => (int) $line['account_id'],
                'amount' => $line['amount'],
                'tax_rate' => $line['tax_rate'] ?? 0,
                'description' => $line['description'] ?? null,
                'cost_center_id' => $line['cost_center_id'] ?? null,
                'profit_center_id' => $line['profit_center_id'] ?? null,
            ];
        }

        try {
            $vouchers->post(
                $store,
                $branch,
                $data['voucher_date'],
                $data['kind'],
                $data['settlement_type'],
                isset($data['treasury_account_id']) ? (int) $data['treasury_account_id'] : null,
                isset($data['party_id']) ? (int) $data['party_id'] : null,
                $data['reference'] ?? null,
                $data['description'] ?? null,
                $lines,
                $request->user(),
                $data['submission_token'],
            );
        } catch (DomainException $exception) {
            throw ValidationException::withMessages(['voucher' => $exception->getMessage()]);
        }

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => 'سند هزینه/درآمد ثبت و سند حسابداری آن صادر شد.',
        ]);

        return to_route('treasury-vouchers.index');
    }

    /**
     * @return array<int, array{id: int, code: string, name: string}>
     */
    private function accountOptions(Store $store, AccountType $type): array
    {
        return Account::query()
            ->where('store_id', $store->id)
            ->where('level', AccountLevel::Subsidiary)
            ->where('type', $type)
            ->where('is_active', true)
            ->orderBy('code')
            ->get(['id', 'code', 'name'])
            ->map(fn (Account $account): array => [
                'id' => $account->id,
                'code' => $account->code,
                'name' => $account->name,
            ])
            ->values()
            ->all();
    }

    /**
     * @return array<int, array{id: int, code: string, name: string}>
     */
    private function dimensionOptions(Store $store, string $code): array
    {
        $type = DimensionType::query()
            ->where('code', $code)
            ->where('is_active', true)
            ->where(function ($query) use ($store): void {
                $query->whereNull('store_id')->orWhere('store_id', $store->id);
            })
            ->orderByRaw('store_id IS NULL ASC')
            ->first();

        if (! $type) {
            return [];
        }

        return DimensionValue::query()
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
            ->values()
            ->all();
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
