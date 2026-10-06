<?php

namespace App\Console\Commands;

use App\Services\TeacherEvaluation\ReminderService;
use Illuminate\Console\Command;

class TeacherEvalSendReminders extends Command
{
    protected $signature = 'teacher-eval:send-reminders';

    protected $description = 'Send in-app reminders for improvement-plan actions, conferences and stalled plans';

    public function handle(ReminderService $reminders): int
    {
        $this->info('Sent '.$reminders->run().' reminder(s).');

        return self::SUCCESS;
    }
}
