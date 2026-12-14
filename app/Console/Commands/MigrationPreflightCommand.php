<?php

namespace App\Console\Commands;

use App\Models\Store;
use App\Services\Reporting\MigrationPreflightService;
use Illuminate\Console\Command;

class MigrationPreflightCommand extends Command
{
    protected $signature = 'accounting:migration:preflight
        {--store=MAIN : Store code}
        {--as-of= : Preflight date}
        {--json : Output JSON}';

    protected $description = 'بازرسی خواندنی آمادگی انتقال نهایی با مانع‌های سطح‌سند';

    public function handle(MigrationPreflightService $preflight): int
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
        $report = $preflight->report(
            $store,
            is_string($asOfOption) && $asOfOption !== ''
                ? $asOfOption
                : now()->toDateString(),
        );

        if ($this->option('json')) {
            $this->line((string) json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        } else {
            $this->table(
                ['Severity', 'Code', 'Reference', 'Problem', 'Resolution'],
                array_map(fn (array $issue): array => [
                    $issue['severity'],
                    $issue['code'],
                    $issue['reference'],
                    $issue['message'],
                    $issue['resolution'],
                ], $report['issues']),
            );
            $this->info(sprintf(
                'Ready: %s | blockers: %d | warnings: %d',
                $report['ready'] ? 'yes' : 'no',
                $report['counts']['blockers'],
                $report['counts']['warnings'],
            ));
        }

        return $report['ready'] ? self::SUCCESS : self::FAILURE;
    }
}
