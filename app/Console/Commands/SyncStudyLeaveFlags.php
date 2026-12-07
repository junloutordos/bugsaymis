<?php

namespace App\Console\Commands;

use App\Services\HR\StudyLeaveService;
use Illuminate\Console\Command;

class SyncStudyLeaveFlags extends Command
{
    protected $signature = 'study-leave:sync';

    protected $description = 'Refresh users.on_study_leave so Full-time study leave starts and ends on its dates';

    public function handle(StudyLeaveService $service): int
    {
        $this->info('Synced '.$service->syncAllFlags().' employee(s).');

        return self::SUCCESS;
    }
}
