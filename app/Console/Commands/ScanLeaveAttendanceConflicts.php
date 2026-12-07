<?php

namespace App\Console\Commands;

use App\Services\HR\LeaveAttendanceConflictService;
use Illuminate\Console\Command;

class ScanLeaveAttendanceConflicts extends Command
{
    protected $signature = 'leave:scan-punch-conflicts {--no-notify : Update the list without emailing anyone}';

    protected $description = 'Find approved leave days that have DTR punches, for HR to review';

    public function handle(LeaveAttendanceConflictService $service): int
    {
        $result = $service->scan();
        $this->info("Opened {$result['opened']}, cleared {$result['cleared']}.");

        if (! $this->option('no-notify')) {
            $this->info('Notified about ' . $service->notifyNew() . ' leave application(s).');
        }

        return self::SUCCESS;
    }
}
