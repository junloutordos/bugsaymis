<?php

namespace App\Console\Commands;

use App\Services\Approvals\ApproverEmailService;
use Illuminate\Console\Command;

class EmailPendingApprovals extends Command
{
    protected $signature = 'approvals:email-pending {--dry-run : List who would be told about what, without writing or sending}';

    protected $description = 'Email approvers about items that newly reached their Approvals Inbox';

    public function handle(ApproverEmailService $service): int
    {
        if ($this->option('dry-run')) {
            foreach ($service->preview() as $who => $types) {
                $this->line($who);
                foreach ($types as $type => $n) {
                    $this->line("  {$type}: {$n}");
                }
            }

            return self::SUCCESS;
        }

        $r = $service->run();
        $this->info("Emails queued: {$r['emailed']} ({$r['items']} pending items checked)");

        return self::SUCCESS;
    }
}
