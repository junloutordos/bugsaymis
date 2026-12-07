<?php

namespace App\Console\Commands;

use App\Services\ResidenceHall\HousekeepingChecklistService;
use Illuminate\Console\Command;

/** SWR-2026-0057 — Monday–Friday 08:00 (routes/console.php): tells the SSD Chief which halls have not submitted the Good Housekeeping Checklist. */
class SendHousekeepingMissedReminder extends Command
{
    protected $signature = 'rh:send-housekeeping-reminder {--date= : Day to check (Y-m-d); defaults to today}';
    protected $description = 'Remind the SSD Chief of halls with no submitted Good Housekeeping Checklist';

    public function handle(HousekeepingChecklistService $service): int
    {
        $r = $service->sendMissedReminder($this->option('date') ?: null);
        $this->info("Day {$r['date']}: {$r['halls']} hall(s) not submitted, {$r['notified']} chief(s) notified.");

        return self::SUCCESS;
    }
}
