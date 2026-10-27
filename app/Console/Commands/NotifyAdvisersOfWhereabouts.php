<?php

namespace App\Console\Commands;

use App\Services\HomeroomAttendance\AdviserWhereaboutsDigestService;
use Illuminate\Console\Command;

class NotifyAdvisersOfWhereabouts extends Command
{
    protected $signature = 'homeroom:notify-advisers-whereabouts';

    protected $description = 'End-of-day notice to homeroom advisers about students who need attention today';

    public function handle(AdviserWhereaboutsDigestService $digest): int
    {
        $r = $digest->run();
        $this->info("advisers={$r['advisers']} notified={$r['notified']}");

        return self::SUCCESS;
    }
}
