<?php

namespace App\Console\Commands;

use App\Services\Approvals\ApproverEmailService;
use Illuminate\Console\Command;

class EmailPendingApprovals extends Command
{
    protected $signature = 'approvals:email-pending';

    protected $description = 'Email approvers about items that newly reached their Approvals Inbox';

    public function handle(ApproverEmailService $service): int
    {
        $r = $service->run();
        $this->info("Emails queued: {$r['emailed']} ({$r['items']} pending items checked)");

        return self::SUCCESS;
    }
}
