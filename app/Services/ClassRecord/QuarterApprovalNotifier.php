<?php

namespace App\Services\ClassRecord;

use App\Models\ClassRecord\ClassRecordQuarterApproval;
use App\Models\User;

class QuarterApprovalNotifier
{
    public function handoff(ClassRecordQuarterApproval $a): void {}

    public function returned(ClassRecordQuarterApproval $a, User $by): void {}

    public function approved(ClassRecordQuarterApproval $a): void {}

    public function unlockDecided(ClassRecordQuarterApproval $a): void {}
}
