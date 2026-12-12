<?php

namespace App\Console\Commands;

use App\Models\Store;
use App\Services\Reporting\ReconciliationService;
use Illuminate\Console\Command;

class ReconcileCommand extends Command
{
    protected $signature = 'accounting:reconcile
        {--store=MAIN : Store code}
        {--as-of= : Reconciliation date}
        {--json : Output JSON}';

    protected $description = 'Reconcile GL with inventory, receivables, payables, VAT, treasury and in-transit';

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
        $report = $reconciliation->report(
            $store,
            is_string($asOfOption) && $asOfOption !== ''
                ? $asOfOption
                : now()->toDateString(),
        );

        if ($this->option('json')) {
            $this->line((string) json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        } else {
            $this->table(
                ['Check', 'Status', 'Value', 'Expected', 'Difference'],
                array_map(fn (array $check): array => [
                    $check['label'],
                    $check['status'],
                    $check['value'],
                    $check['expected'],
                    $check['difference'],
                ], $report['checks']),
            );
            $this->info(sprintf(
                'OK: %d | Warning: %d | Failed: %d',
                $report['summary']['ok'],
                $report['summary']['warning'],
                $report['summary']['failed'],
            ));
        }

        return $report['summary']['healthy'] ? self::SUCCESS : self::FAILURE;
    }
}
