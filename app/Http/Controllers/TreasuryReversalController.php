<?php

namespace App\Http\Controllers;

use App\Enums\TreasuryDocumentStatus;
use App\Enums\TreasuryReversalType;
use App\Http\Requests\TreasuryReversalRequest;
use App\Models\Branch;
use App\Models\CapitalTransaction;
use App\Models\Payment;
use App\Models\Receipt;
use App\Models\Store;
use App\Models\TreasuryAllocationBatch;
use App\Models\TreasuryNettingBatch;
use App\Models\TreasuryReversal;
use App\Models\TreasuryTransfer;
use App\Models\TreasuryVoucher;
use App\Services\Branches\BranchContextService;
use App\Services\Treasury\TreasuryReversalService;
use App\Support\Decimal;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class TreasuryReversalController extends Controller
{
    public function index(
        Request $request,
        BranchContextService $branches,
    ): Response {
        abort_unless($request->user()?->canManageTreasury(), 403);

        $store = $this->mainStore();
        $branch = $branches->active($request->user(), $store);
        $reversals = TreasuryReversal::query()
            ->with('reversalJournalEntry:id,entry_number')
            ->where('store_id', $store->id)
            ->where('branch_id', $branch->id)
            ->get()
            ->keyBy(fn (TreasuryReversal $reversal): string => $reversal->document_type->value.':'.$reversal->document_id);

        $rows = collect()
            ->concat($this->receiptRows($store, $branch))
            ->concat($this->paymentRows($store, $branch))
            ->concat($this->allocationRows($store, $branch))
            ->concat($this->nettingRows($store, $branch))
            ->concat($this->transferRows($store, $branch))
            ->concat($this->voucherRows($store, $branch))
            ->concat($this->capitalRows($store, $branch))
            ->map(function (array $row) use ($reversals): array {
                $reversal = $reversals->get($row['document_type'].':'.$row['document_id']);

                return [
                    ...$row,
                    'reversed' => $reversal !== null || $row['status'] === 'reversed',
                    'reversal_entry_number' => $reversal?->reversalJournalEntry?->entry_number,
                    'reversal_reason' => $reversal?->reason,
                    'reversed_at' => $reversal?->created_at?->toDateTimeString(),
                ];
            })
            ->sortByDesc(fn (array $row): string => $row['date'].'#'.$row['document_type'].'#'.str_pad(
                (string) $row['document_id'],
                12,
                '0',
                STR_PAD_LEFT,
            ))
            ->take(120)
            ->values();

        return Inertia::render('treasury/Reversals', [
            'defaults' => [
                'submission_token' => (string) Str::uuid(),
            ],
            'branch' => ['id' => $branch->id, 'name' => $branch->name],
            'rows' => $rows,
        ]);
    }

    public function store(
        TreasuryReversalRequest $request,
        TreasuryReversalService $reversals,
        BranchContextService $branches,
    ): RedirectResponse {
        $store = $this->mainStore();
        $branch = $branches->active($request->user(), $store);
        $data = $request->validated();

        try {
            $reversal = $reversals->reverse(
                $store,
                $branch,
                $data['document_type'],
                (int) $data['document_id'],
                $data['reason'],
                $request->user(),
                $data['submission_token'],
            );
        } catch (DomainException $exception) {
            throw ValidationException::withMessages(['reversal' => $exception->getMessage()]);
        }

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => "سند ابطال {$reversal->reversalJournalEntry?->entry_number} ثبت شد.",
        ]);

        return to_route('treasury-reversals.index');
    }

    /**
     * @return Collection<int, array{document_type: string, type_label: string, document_id: int, number: string, date: string, amount: string, detail: string|null, status: string}>
     */
    private function receiptRows(Store $store, Branch $branch): Collection
    {
        return Receipt::query()
            ->with('treasuryAccount:id,name')
            ->where('store_id', $store->id)
            ->where('branch_id', $branch->id)
            ->whereIn('status', [
                TreasuryDocumentStatus::Confirmed,
                TreasuryDocumentStatus::Reversed,
            ])
            ->orderByDesc('receipt_date')
            ->orderByDesc('id')
            ->limit(30)
            ->get()
            ->map(fn (Receipt $receipt): array => $this->row(
                TreasuryReversalType::Receipt,
                $receipt->id,
                $receipt->receipt_number,
                $receipt->receipt_date->toDateString(),
                $receipt->amount,
                $receipt->treasuryAccount?->name,
                (string) $receipt->status->value,
            ));
    }

    /**
     * @return Collection<int, array{document_type: string, type_label: string, document_id: int, number: string, date: string, amount: string, detail: string|null, status: string}>
     */
    private function paymentRows(Store $store, Branch $branch): Collection
    {
        return Payment::query()
            ->with('treasuryAccount:id,name')
            ->where('store_id', $store->id)
            ->where('branch_id', $branch->id)
            ->whereIn('status', [
                TreasuryDocumentStatus::Confirmed,
                TreasuryDocumentStatus::Reversed,
            ])
            ->orderByDesc('payment_date')
            ->orderByDesc('id')
            ->limit(30)
            ->get()
            ->map(fn (Payment $payment): array => $this->row(
                TreasuryReversalType::Payment,
                $payment->id,
                $payment->payment_number,
                $payment->payment_date->toDateString(),
                $payment->amount,
                $payment->treasuryAccount?->name,
                (string) $payment->status->value,
            ));
    }

    /**
     * @return Collection<int, array{document_type: string, type_label: string, document_id: int, number: string, date: string, amount: string, detail: string|null, status: string}>
     */
    private function allocationRows(Store $store, Branch $branch): Collection
    {
        return TreasuryAllocationBatch::query()
            ->with('party:id,name')
            ->where('store_id', $store->id)
            ->where('branch_id', $branch->id)
            ->whereIn('status', ['posted', 'reversed'])
            ->orderByDesc('allocation_date')
            ->orderByDesc('id')
            ->limit(30)
            ->get()
            ->map(fn (TreasuryAllocationBatch $batch): array => $this->row(
                TreasuryReversalType::Allocation,
                $batch->id,
                "ALLOC-{$batch->id}",
                $batch->allocation_date->toDateString(),
                $batch->amount,
                $batch->party?->name,
                $batch->status,
            ));
    }

    /**
     * @return Collection<int, array{document_type: string, type_label: string, document_id: int, number: string, date: string, amount: string, detail: string|null, status: string}>
     */
    private function nettingRows(Store $store, Branch $branch): Collection
    {
        return TreasuryNettingBatch::query()
            ->with('party:id,name')
            ->where('store_id', $store->id)
            ->where('branch_id', $branch->id)
            ->whereIn('status', ['posted', 'reversed'])
            ->orderByDesc('netting_date')
            ->orderByDesc('id')
            ->limit(30)
            ->get()
            ->map(fn (TreasuryNettingBatch $batch): array => $this->row(
                TreasuryReversalType::Netting,
                $batch->id,
                "NET-{$batch->id}",
                $batch->netting_date->toDateString(),
                $batch->amount,
                $batch->party?->name,
                $batch->status,
            ));
    }

    /**
     * @return Collection<int, array{document_type: string, type_label: string, document_id: int, number: string, date: string, amount: string, detail: string|null, status: string}>
     */
    private function transferRows(Store $store, Branch $branch): Collection
    {
        return TreasuryTransfer::query()
            ->where('store_id', $store->id)
            ->where('branch_id', $branch->id)
            ->whereIn('status', ['posted', 'reversed'])
            ->orderByDesc('transfer_date')
            ->orderByDesc('id')
            ->limit(30)
            ->get()
            ->map(fn (TreasuryTransfer $transfer): array => $this->row(
                TreasuryReversalType::Transfer,
                $transfer->id,
                $transfer->transfer_number,
                $transfer->transfer_date->toDateString(),
                $transfer->amount,
                $transfer->description,
                $transfer->status,
            ));
    }

    /**
     * @return Collection<int, array{document_type: string, type_label: string, document_id: int, number: string, date: string, amount: string, detail: string|null, status: string}>
     */
    private function voucherRows(Store $store, Branch $branch): Collection
    {
        return TreasuryVoucher::query()
            ->where('store_id', $store->id)
            ->where('branch_id', $branch->id)
            ->whereIn('status', ['posted', 'reversed'])
            ->orderByDesc('voucher_date')
            ->orderByDesc('id')
            ->limit(30)
            ->get()
            ->map(fn (TreasuryVoucher $voucher): array => $this->row(
                TreasuryReversalType::Voucher,
                $voucher->id,
                $voucher->document_number,
                $voucher->voucher_date->toDateString(),
                $voucher->total,
                $voucher->kind->label(),
                $voucher->status,
            ));
    }

    /**
     * @return Collection<int, array{document_type: string, type_label: string, document_id: int, number: string, date: string, amount: string, detail: string|null, status: string}>
     */
    private function capitalRows(Store $store, Branch $branch): Collection
    {
        return CapitalTransaction::query()
            ->where('store_id', $store->id)
            ->where('branch_id', $branch->id)
            ->whereIn('status', ['posted', 'reversed'])
            ->orderByDesc('transaction_date')
            ->orderByDesc('id')
            ->limit(30)
            ->get()
            ->map(fn (CapitalTransaction $transaction): array => $this->row(
                TreasuryReversalType::Capital,
                $transaction->id,
                $transaction->document_number,
                $transaction->transaction_date->toDateString(),
                $transaction->amount,
                $transaction->kind->label(),
                $transaction->status,
            ));
    }

    /**
     * @return array{document_type: string, type_label: string, document_id: int, number: string, date: string, amount: string, detail: string|null, status: string}
     */
    private function row(
        TreasuryReversalType $type,
        int $documentId,
        string $number,
        string $date,
        string|int|float $amount,
        ?string $detail,
        string $status,
    ): array {
        return [
            'document_type' => $type->value,
            'type_label' => $type->label(),
            'document_id' => $documentId,
            'number' => $number,
            'date' => $date,
            'amount' => Decimal::normalize($amount, 2),
            'detail' => $detail,
            'status' => $status,
        ];
    }

    private function mainStore(): Store
    {
        return Store::query()->where('code', 'MAIN')->firstOrFail();
    }
}
