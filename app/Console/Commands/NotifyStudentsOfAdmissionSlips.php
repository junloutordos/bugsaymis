<?php

namespace App\Console\Commands;

use App\Services\HomeroomAttendance\StudentInfractionDigestService;
use Illuminate\Console\Command;

class NotifyStudentsOfAdmissionSlips extends Command
{
    protected $signature = 'admission-slips:notify-students {--morning : Send the morning reminder instead of the end-of-day digest}';

    protected $description = 'Push AtlasGo students who have attendance items that need a Class Admission Slip';

    public function handle(StudentInfractionDigestService $digest): int
    {
        $r = $digest->run((bool) $this->option('morning'));
        $this->info("students={$r['students']} pushed={$r['pushed']} no_token={$r['no_token']}");

        return self::SUCCESS;
    }
}
