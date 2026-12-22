<?php

namespace App\Console\Commands;

use App\Services\IPCRV2\IpcrV2ReminderService;
use Illuminate\Console\Command;

/**
 * Daily IPCR V2 progress-report reminders and escalation. Safe to re-run: every stage is sent once per record and
 * cycle. Use --dry-run to list what would be sent without sending or recording anything.
 */
class SendIpcrV2ProgressReminders extends Command
{
    protected $signature = 'ipcr-v2:progress-reminders {--dry-run : List what would be sent without sending}';
    protected $description = 'Remind employees and supervisors about due/overdue IPCR V2 progress reports and escalate to the Division Chief';

    public function handle(IpcrV2ReminderService $reminders): int
    {
        $result = $reminders->run(null, (bool) $this->option('dry-run'));

        foreach ($result['lines'] as $line) {
            $this->line($line);
        }

        $total = array_sum($result['sent']);
        $this->info(($this->option('dry-run') ? 'Would send ' : 'Sent ') . $total . ' reminder(s): ' . json_encode($result['sent']));

        $raters = $reminders->remindRaters(null, (bool) $this->option('dry-run'));
        foreach ($raters['lines'] as $line) {
            $this->line($line);
        }
        $this->info(($this->option('dry-run') ? 'Would send ' : 'Sent ') . $raters['sent'] . ' rating reminder(s).');

        return self::SUCCESS;
    }
}
