<?php

namespace App\Console\Commands;

use App\Services\ResidenceHall\NightlyMonitoringService;
use Illuminate\Console\Command;

/**
 * SWR-2026-0016 — runs daily at 08:00 (routes/console.php). Tells the SSD Chief how last night's
 * Headcount, Study Time and Lights Off went in each hall. Counts only.
 */
class SendNightlyMonitoringSummary extends Command
{
    protected $signature = 'rh:send-nightly-summary {--date= : Night to summarise (Y-m-d); defaults to last night}';
    protected $description = 'Notify the SSD Chief of last night\'s dorm monitoring records';

    public function handle(NightlyMonitoringService $service): int
    {
        $r = $service->sendMorningSummary($this->option('date') ?: null);

        $this->info("Night {$r['night']}: {$r['halls']} hall(s) to review, {$r['notified']} chief(s) notified.");

        return self::SUCCESS;
    }
}
