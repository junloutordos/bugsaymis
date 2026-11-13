<?php

namespace App\Console\Commands;

use App\Services\HR\DtrSubmissionReminderService;
use Illuminate\Console\Command;

/** Daily DTR submission reminders and escalations. Safe to re-run: each stage is sent once per employee and period. */
class SendDtrSubmissionReminders extends Command
{
    protected $signature = 'dtr:submission-reminders {--dry-run : List what would be sent without sending}';
    protected $description = 'Remind employees to submit their DTR period and escalate overdue ones to the Division Chief / Academic Unit Head';

    public function handle(DtrSubmissionReminderService $reminders): int
    {
        $result = $reminders->run(null, (bool) $this->option('dry-run'));

        foreach ($result['lines'] as $line) {
            $this->line($line);
        }
        $this->info(($this->option('dry-run') ? 'Would send ' : 'Sent ') . array_sum($result['sent']) . ' reminder(s): ' . json_encode($result['sent']));

        return self::SUCCESS;
    }
}
