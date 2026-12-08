<?php

namespace App\Http\Controllers;

use App\Enums\PartyAdjustmentEffect;
use App\Http\Requests\PartyAdjustmentRequest;
use App\Http\Requests\PartyAdjustmentReversalRequest;
use App\Models\FiscalYear;
use App\Models\Party;
use App\Models\PartyAdjustment;
use App\Models\Store;
use App\Services\Branches\BranchContextService;
use App\Services\Parties\PartyAdjustmentService;
use App\Support\BusinessClock;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class PartyAdjustmentController extends Controller
{
    public function index(
        Request $request,
        BranchContextService $branches,
        BusinessClock $clock,
        PartyAdjustmentService $adjustments,
    ): Response {
        $this->authorizeAccess($request);
        $store = $this->mainStore();
        $branch = $branches->active($request->user(), $store);
        $fiscalYear = $this->currentFiscalYear($store);
        $date = max(
            $fiscalYear->starts_on->toDateString(),
            min($fiscalYear->ends_on->toDateString(), $clock->today($store)->toDateString()),
        );
        $parties = Party::query()
            ->with([
                'customer:id,party_id,is_active',
                'supplier:id,party_id,is_active',
            ])
            ->where('store_id', $store->id)
            ->where('is_active', true)
            ->orderBy('name')
            ->get()
            ->map(fn (Party $party): array => [
                'id' => $party->id,
                'code' => $party->code,
                'name' => $party->name,
                'has_customer' => $party->customer !== null && $party->customer->is_active,
                'has_supplier' => $party->supplier !== null && $party->supplier->is_active,
            ])
            ->values();
        $history = PartyAdjustment::query()
            ->with([
                'party:id,code,name',
                'glAccount:id,code,name',
                'journalEntry:id,entry_number',
                'reversalEntry:id,entry_number',
            ])
            ->where('store_id', $store->id)
            ->where('branch_id', $branch->id)
            ->orderByDesc('adjustment_date')
            ->orderByDesc('id')
            ->limit(40)
            ->get()
            ->map(fn (PartyAdjustment $adjustment): array => [
                'id' => $adjustment->id,
                'document_number' => $adjustment->document_number,
                'adjustment_date' => $adjustment->adjustment_date->toDateString(),
                'party' => [
                    'code' => $adjustment->party?->code,
                    'name' => $adjustment->party?->name,
                ],
                'effect' => $adjustment->effect->value,
                'effect_label' => $adjustment->effect->label(),
                'gl_account' => [
                    'code' => $adjustment->glAccount?->code,
                    'name' => $adjustment->glAccount?->name,
                ],
                'amount' => $adjustment->amount,
                'reason' => $adjustment->reason,
                'status' => $adjustment->status,
                'entry_number' => $adjustment->journalEntry?->entry_number,
                'reversal_entry_number' => $adjustment->reversalEntry?->entry_number,
            ]);

        return Inertia::render('parties/Adjustments', [
            'defaults' => [
                'adjustment_date' => $date,
                'submission_token' => (string) Str::uuid(),
            ],
            'fiscal_year' => [
                'title' => $fiscalYear->title,
                'starts_on' => $fiscalYear->starts_on->toDateString(),
                'ends_on' => $fiscalYear->ends_on->toDateString(),
            ],
            'branch' => ['id' => $branch->id, 'name' => $branch->name],
            'parties' => $parties,
            'gl_accounts' => $adjustments->availableGlAccounts($store),
            'effects' => collect(PartyAdjustmentEffect::cases())
                ->map(fn (PartyAdjustmentEffect $effect): array => [
                    'value' => $effect->value,
                    'label' => $effect->label(),
                    'receivable' => $effect->isReceivable(),
                ])
                ->values(),
            'adjustments' => $history,
        ]);
    }

    public function store(
        PartyAdjustmentRequest $request,
        PartyAdjustmentService $adjustments,
        BranchContextService $branches,
    ): RedirectResponse {
        $store = $this->mainStore();
        $branch = $branches->active($request->user(), $store);
        $data = $request->validated();

        try {
            $adjustments->post(
                $store,
                $branch,
                $data['adjustment_date'],
                (int) $data['party_id'],
                $data['effect'],
                (int) $data['gl_account_id'],
                $data['amount'],
                $data['reason'],
                $request->user(),
                $data['submission_token'],
            );
        } catch (DomainException $exception) {
            throw ValidationException::withMessages(['adjustment' => $exception->getMessage()]);
        }

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => 'سند تعدیل طرف‌حساب ثبت و سند حسابداری آن صادر شد.',
        ]);

        return to_route('party-adjustments.index');
    }

    public function reverse(
        PartyAdjustmentReversalRequest $request,
        PartyAdjustment $partyAdjustment,
        PartyAdjustmentService $adjustments,
        BranchContextService $branches,
    ): RedirectResponse {
        $this->authorizeAccess($request);
        $store = $this->mainStore();
        $branch = $branches->active($request->user(), $store);
        abort_unless(
            (int) $partyAdjustment->store_id === (int) $store->id
            && (int) $partyAdjustment->branch_id === (int) $branch->id,
            404,
        );

        try {
            $adjustments->reverse(
                $partyAdjustment,
                $request->validated('reason'),
                $request->user(),
            );
        } catch (DomainException $exception) {
            throw ValidationException::withMessages(['reversal' => $exception->getMessage()]);
        }

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => 'سند تعدیل طرف‌حساب ابطال شد.',
        ]);

        return to_route('party-adjustments.index');
    }

    private function authorizeAccess(Request $request): void
    {
        $user = $request->user();
        abort_unless(
            $user->canManageParties() && $user->canApproveJournalEntries(),
            403,
        );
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
