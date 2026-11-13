<?php

namespace App\Console\Commands;

use App\Services\HR\DtrSubmissionMonitor;
use App\Services\HR\DtrSubmissionReminderService;
use App\Services\HR\DtrSubmissionService;
use Carbon\Carbon;
use Illuminate\Console\Command;

/**
 * Locks every unsubmitted period once today is later than the period's lock date (period end + the configured
 * working days). A period HR unlocked is left alone for the same number of working days. Idempotent.
 */
class DtrSubmissionsAutoLock extends Command
{
    protected $signature = 'dtr:submissions:auto-lock {--dry-run : List what would be locked without locking}';
    protected $description = 'Auto-lock unsubmitted DTR periods past their lock date';

    public function handle(DtrSubmissionMonitor $monitor, DtrSubmissionService $svc, DtrSubmissionReminderService $employees): int
    {
        $today = now()->startOfDay();
        $people = $employees->employees();
        $count = 0;

        $svc->preloadHolidays();
        foreach ($monitor->rowsFor($people, null, $today) as $row) {
            if (in_array($row['state'], ['locked', 'submitted', 'approved'], true) || ! $today->gt(Carbon::parse($row['lock_date']))) {
                continue;
            }
            $u = $people->firstWhere('id', $row['user_id']);
            if ($row['unlocked_at']) {
                $graceEnd = $svc->addWorkingDays(Carbon::parse($row['unlocked_at'])->startOfDay(), $svc->settings($row['group'])->auto_lock_working_days, $u->emp_category);
                if ($today->lte($graceEnd)) {
                    continue;
                }
            }

            $count++;
            $this->line(($this->option('dry-run') ? '[dry] ' : '') . "lock: {$u->name} {$row['period_from']} → {$row['period_to']}");
            if (! $this->option('dry-run')) {
                $svc->lock($u, $row['period_from'], $row['period_to'], null, 'Auto-locked: not submitted before the lock date.', 'auto');
            }
        }
        $svc->flushHolidays();

        $this->info(($this->option('dry-run') ? 'Would lock ' : 'Locked ') . $count . ' period(s).');

        return self::SUCCESS;
    }
}
