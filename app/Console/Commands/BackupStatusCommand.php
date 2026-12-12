<?php

namespace App\Console\Commands;

use App\Models\BackupRun;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

class BackupStatusCommand extends Command
{
    protected $signature = 'backup:status';

    protected $description = 'Fail when the latest encrypted backup is missing or stale';

    public function handle(): int
    {
        if (Schema::hasTable('backup_runs')) {
            $run = BackupRun::query()
                ->where('status', 'succeeded')
                ->latest('started_at')
                ->first();

            if ($run !== null) {
                if ($run->started_at->lt(now()->subHours(26))) {
                    $this->error('The latest successful backup is stale.');

                    return self::FAILURE;
                }

                $this->info('Recent encrypted backup found: '.$run->started_at->toDateTimeString());

                return self::SUCCESS;
            }
        }

        $files = glob(rtrim((string) config('backup.path'), DIRECTORY_SEPARATOR).'/*.bak.enc') ?: [];
        $latest = $files === [] ? null : (int) max(array_map('filemtime', $files));

        if ($latest === null || $latest < now()->subHours(26)->getTimestamp()) {
            $this->error('No recent encrypted backup was found.');

            return self::FAILURE;
        }

        $this->info('Recent encrypted backup found: '.date('Y-m-d H:i:s', $latest));

        return self::SUCCESS;
    }
}
