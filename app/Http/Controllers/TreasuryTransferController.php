<?php

namespace App\Http\Controllers;

use App\Http\Requests\TreasuryTransferRequest;
use App\Models\FiscalYear;
use App\Models\Store;
use App\Models\TreasuryAccount;
use App\Models\TreasuryTransfer;
use App\Services\Branches\BranchContextService;
use App\Services\Treasury\TreasuryTransferService;
use App\Support\BusinessClock;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class TreasuryTransferController extends Controller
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

        $accounts = TreasuryAccount::query()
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
                'is_default' => $account->is_default,
                'gl_account' => [
                    'code' => $account->glAccount->code,
                    'name' => $account->glAccount->name,
                ],
            ])
            ->values();

        $transfers = TreasuryTransfer::query()
            ->with([
                'sourceTreasuryAccount:id,code,name,type',
                'destinationTreasuryAccount:id,code,name,type',
                'journalEntry:id,entry_number',
            ])
            ->where('store_id', $store->id)
            ->where('branch_id', $branch->id)
            ->orderByDesc('transfer_date')
            ->orderByDesc('id')
            ->limit(30)
            ->get()
            ->map(fn (TreasuryTransfer $transfer): array => [
                'id' => $transfer->id,
                'transfer_number' => $transfer->transfer_number,
                'transfer_date' => $transfer->transfer_date->toDateString(),
                'amount' => $transfer->amount,
                'reference' => $transfer->reference,
                'description' => $transfer->description,
                'entry_number' => $transfer->journalEntry?->entry_number,
                'source' => [
                    'code' => $transfer->sourceTreasuryAccount?->code,
                    'name' => $transfer->sourceTreasuryAccount?->name,
                    'type' => $transfer->sourceTreasuryAccount?->type->value,
                ],
                'destination' => [
                    'code' => $transfer->destinationTreasuryAccount?->code,
                    'name' => $transfer->destinationTreasuryAccount?->name,
                    'type' => $transfer->destinationTreasuryAccount?->type->value,
                ],
            ]);

        return Inertia::render('treasury/Transfers', [
            'defaults' => [
                'transfer_date' => $date,
                'submission_token' => (string) Str::uuid(),
            ],
            'fiscal_year' => [
                'title' => $fiscalYear->title,
                'starts_on' => $fiscalYear->starts_on->toDateString(),
                'ends_on' => $fiscalYear->ends_on->toDateString(),
            ],
            'branch' => ['id' => $branch->id, 'name' => $branch->name],
            'accounts' => $accounts,
            'transfers' => $transfers,
        ]);
    }

    public function store(
        TreasuryTransferRequest $request,
        TreasuryTransferService $transfers,
        BranchContextService $branches,
    ): RedirectResponse {
        $store = $this->mainStore();
        $branch = $branches->active($request->user(), $store);
        $data = $request->validated();

        try {
            $transfers->transfer(
                $store,
                $branch,
                $data['transfer_date'],
                (int) $data['source_treasury_account_id'],
                (int) $data['destination_treasury_account_id'],
                $data['amount'],
                $data['reference'] ?? null,
                $data['description'] ?? null,
                $request->user(),
                $data['submission_token'],
            );
        } catch (DomainException $exception) {
            throw ValidationException::withMessages(['transfer' => $exception->getMessage()]);
        }

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => 'انتقال وجه ثبت و سند حسابداری آن صادر شد.',
        ]);

        return to_route('treasury-transfers.index');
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
