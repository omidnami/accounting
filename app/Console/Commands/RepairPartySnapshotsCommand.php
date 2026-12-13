<?php

namespace App\Console\Commands;

use App\Enums\CheckStatus;
use App\Enums\CheckType;
use App\Enums\InvoiceStatus;
use App\Enums\TreasuryDocumentStatus;
use App\Models\Check;
use App\Models\Invoice;
use App\Models\Party;
use App\Models\Payment;
use App\Models\Receipt;
use App\Models\Store;
use App\Services\Audit\AuditLogService;
use App\Services\Parties\PartySnapshotService;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class RepairPartySnapshotsCommand extends Command
{
    protected $signature = 'accounting:repair:party-snapshots
        {--store=MAIN : Store code}
        {--apply : Write legacy_current snapshots with audit}
        {--dry-run : Report candidates without writing (default)}';

    protected $description = 'Backfill missing party snapshots on finalized documents with explicit legacy_current provenance';

    public function __construct(private readonly AuditLogService $audit)
    {
        parent::__construct();
    }

    public function handle(PartySnapshotService $snapshots): int
    {
        if ($this->option('apply') && $this->option('dry-run')) {
            $this->error('--apply and --dry-run cannot be used together.');

            return self::FAILURE;
        }

        $apply = (bool) $this->option('apply');
        $storeCode = $this->option('store');
        $store = Store::query()
            ->where('code', is_string($storeCode) ? $storeCode : 'MAIN')
            ->first();

        if ($store === null) {
            $this->error('Store not found.');

            return self::FAILURE;
        }

        $candidates = $this->candidates($store);
        $applied = 0;
        $unresolved = 0;

        foreach ($candidates as $candidate) {
            /** @var Party|null $party */
            $party = $candidate['party'];
            $model = $candidate['model'];
            $reference = $candidate['reference'];

            if ($party === null) {
                $unresolved++;
                $this->warn("[unresolved-party] {$candidate['type']} {$reference}");

                continue;
            }

            if (! $apply) {
                $this->line("[would_backfill] {$candidate['type']} {$reference} → party {$party->code} {$party->name}");

                continue;
            }

            $snapshot = [...$snapshots->capture($party), 'legacy_current' => true];
            $encoded = json_encode($snapshot, JSON_THROW_ON_ERROR);
            DB::table($candidate['table'])
                ->where('id', $model->getKey())
                ->update(['party_snapshot' => $encoded, 'updated_at' => now()]);
            $this->audit->record(
                'party_snapshot_backfilled',
                $model,
                ['party_snapshot' => null],
                ['party_snapshot' => $snapshot, 'source' => 'legacy_current'],
                "پرکردن Party Snapshot سند {$reference} از هویت فعلی با تأیید مالک داده",
            );
            $applied++;
            $this->line("[backfilled] {$candidate['type']} {$reference} → party {$party->code}");
        }

        $this->info(sprintf(
            '%s: candidates=%d, applied=%d, unresolved=%d',
            $apply ? 'apply' : 'dry-run',
            count($candidates),
            $applied,
            $unresolved,
        ));

        return $unresolved === 0 ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @return array<int, array{type: string, table: string, reference: string, model: Model, party: Party|null}>
     */
    private function candidates(Store $store): array
    {
        $candidates = [];

        Invoice::query()
            ->where('store_id', $store->id)
            ->whereIn('status', [
                InvoiceStatus::Confirmed,
                InvoiceStatus::PartiallyPaid,
                InvoiceStatus::Paid,
                InvoiceStatus::Reversed,
            ])
            ->whereNull('party_snapshot')
            ->with(['customer.party', 'supplier.party'])
            ->orderBy('id')
            ->each(function (Invoice $invoice) use (&$candidates): void {
                $party = $invoice->type->value === 'sales'
                    ? $invoice->customer?->party
                    : $invoice->supplier?->party;
                $candidates[] = [
                    'type' => 'invoice:'.$invoice->type->value,
                    'table' => 'invoices',
                    'reference' => $invoice->invoice_number,
                    'model' => $invoice,
                    'party' => $party,
                ];
            });

        Receipt::query()
            ->where('store_id', $store->id)
            ->whereIn('status', [TreasuryDocumentStatus::Confirmed, TreasuryDocumentStatus::Bounced])
            ->whereNull('party_snapshot')
            ->with('customer.party')
            ->orderBy('id')
            ->each(function (Receipt $receipt) use (&$candidates): void {
                $candidates[] = [
                    'type' => 'receipt',
                    'table' => 'receipts',
                    'reference' => $receipt->receipt_number,
                    'model' => $receipt,
                    'party' => $receipt->customer?->party,
                ];
            });

        Payment::query()
            ->where('store_id', $store->id)
            ->whereIn('status', [TreasuryDocumentStatus::Confirmed, TreasuryDocumentStatus::Bounced])
            ->whereNull('party_snapshot')
            ->with('supplier.party')
            ->orderBy('id')
            ->each(function (Payment $payment) use (&$candidates): void {
                $candidates[] = [
                    'type' => 'payment',
                    'table' => 'payments',
                    'reference' => $payment->payment_number,
                    'model' => $payment,
                    'party' => $payment->supplier?->party,
                ];
            });

        Check::query()
            ->where('store_id', $store->id)
            ->whereIn('status', [CheckStatus::Collected, CheckStatus::Spent, CheckStatus::Bounced])
            ->whereNull('party_snapshot')
            ->with(['customer.party', 'supplier.party'])
            ->orderBy('id')
            ->each(function (Check $check) use (&$candidates): void {
                $party = $check->type === CheckType::Receivable
                    ? $check->customer?->party
                    : $check->supplier?->party;
                $candidates[] = [
                    'type' => 'check',
                    'table' => 'checks',
                    'reference' => $check->document_number,
                    'model' => $check,
                    'party' => $party,
                ];
            });

        return $candidates;
    }
}
