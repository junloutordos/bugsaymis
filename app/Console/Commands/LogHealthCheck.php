<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class LogHealthCheck extends Command
{
    protected $signature   = 'log:health';
    protected $description = 'Warn when the disk is running low';

    public function handle(): int
    {
        $path  = storage_path('logs');
        $total = disk_total_space($path);
        if ($total <= 0) {
            return self::SUCCESS;
        }

        $freePct = round((disk_free_space($path) / $total) * 100, 1);
        $this->line("Disk free: {$freePct}%");
        if ($freePct >= 20) {
            $this->info('Disk space: OK');

            return self::SUCCESS;
        }

        $issue = ($freePct < 10 ? 'Critical: only ' : 'Warning: ')."{$freePct}% disk space free";
        $this->warn($issue);
        Log::channel('security')->warning('[log:health] '.$issue);

        return self::FAILURE;
    }
}
