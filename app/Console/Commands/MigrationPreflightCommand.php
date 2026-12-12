<?php

namespace App\Console\Commands;

use App\Enums\CheckStatus;
use App\Enums\InvoiceStatus;
use App\Enums\TreasuryDocumentStatus;
use App\Models\Store;
use App\Services\Reporting\ReconciliationService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class MigrationPreflightCommand extends Command
{
    protected $signature = 'accounting:migration:preflight
        {--store=MAIN : Store code}
        {--as-of= : Preflight date}
        {--json : Output JSON}';

    protected $description = 'Read-only cutover preflight for accounting data and parity';

    public function handle(ReconciliationService $reconciliation): int
    {
        $storeCode = $this->option('store');
        $store = Store::query()
            ->where('code', is_string($storeCode) ? $storeCode : 'MAIN')
            ->first();

        if ($store === null) {
            $this->error('Store not found.');

            return self::FAILURE;
        }

        $asOfOption = $this->option('as-of');
        $asOf = is_string($asOfOption) && $asOfOption !== ''
            ? $asOfOption
            : now()->toDateString();
        $parity = $reconciliation->report($store, $asOf);
        $openPos = (int) DB::table('pos_sessions')
            ->where('store_id', $store->id)
            ->whereNull('closed_at')
            ->count();
        $missingInvoiceSnapshots = (int) DB::table('invoices')
            ->where('store_id', $store->id)
            ->whereIn('status', [
                InvoiceStatus::Confirmed->value,
                InvoiceStatus::PartiallyPaid->value,
                InvoiceStatus::Paid->value,
                InvoiceStatus::Reversed->value,
            ])
            ->whereNull('party_snapshot')
            ->count();
        $missingTreasurySnapshots = 0;

        foreach (['receipts', 'payments'] as $table) {
            $missingTreasurySnapshots += (int) DB::table($table)
                ->where('store_id', $store->id)
                ->whereIn('status', [
                    TreasuryDocumentStatus::Confirmed->value,
                    TreasuryDocumentStatus::Bounced->value,
                ])
                ->whereNull('party_snapshot')
                ->count();
        }

        $missingCheckSnapshots = (int) DB::table('checks')
            ->where('store_id', $store->id)
            ->whereIn('status', [
                CheckStatus::Collected->value,
                CheckStatus::Spent->value,
                CheckStatus::Bounced->value,
            ])
            ->whereNull('party_snapshot')
            ->count();
        $missingPartySnapshots = $missingInvoiceSnapshots
            + $missingTreasurySnapshots
            + $missingCheckSnapshots;
        $unlinkedMovements = (int) DB::table('inventory_movements')
            ->where('store_id', $store->id)
            ->whereNull('source_type')
            ->count();
        $blockers = [];

        foreach ($parity['checks'] as $check) {
            if ($check['status'] === 'failed') {
                $blockers[] = $check['label'].' — اختلاف: '.$check['difference'];
            }
        }

        if ($openPos > 0) {
            $blockers[] = "شیفت باز صندوق: {$openPos}";
        }

        if ($missingPartySnapshots > 0) {
            $blockers[] = "سند نهایی بدون Party Snapshot: {$missingPartySnapshots}";
        }

        $warnings = [];

        foreach ($parity['checks'] as $check) {
            if ($check['status'] === 'warning') {
                $warnings[] = $check['label'].' — اختلاف: '.$check['difference'];
            }
        }

        if ($unlinkedMovements > 0) {
            $warnings[] = "حرکت انبار بدون منبع: {$unlinkedMovements}";
        }

        $payload = [
            'as_of' => $asOf,
            'blockers' => $blockers,
            'warnings' => $warnings,
            'parity' => $parity['summary'],
            'counts' => [
                'open_pos_sessions' => $openPos,
                'missing_party_snapshots' => $missingPartySnapshots,
                'missing_invoice_snapshots' => $missingInvoiceSnapshots,
                'missing_treasury_snapshots' => $missingTreasurySnapshots,
                'missing_check_snapshots' => $missingCheckSnapshots,
                'unlinked_inventory_movements' => $unlinkedMovements,
            ],
            'ready' => $blockers === [],
        ];

        if ($this->option('json')) {
            $this->line((string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        } else {
            foreach ($blockers as $blocker) {
                $this->error($blocker);
            }

            foreach ($warnings as $warning) {
                $this->warn($warning);
            }

            $this->info($blockers === []
                ? 'Cutover preflight passed (read-only check).'
                : 'Cutover preflight failed.');
        }

        return $payload['ready'] ? self::SUCCESS : self::FAILURE;
    }
}
