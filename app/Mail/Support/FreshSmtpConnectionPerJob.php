<?php

namespace App\Mail\Support;

use Illuminate\Mail\MailManager;
use Illuminate\Queue\Events\JobProcessing;

/**
 * The queue worker lives for hours and would reuse one SMTP connection between
 * jobs. OED's SES relay drops an idle connection after ~15 s and pushes
 * "451 4.4.2 Timeout waiting for data from client", which the next send then
 * reads as its reply and fails (hundreds of failed_jobs since the 10-30
 * cutover; the default worker runs --tries=1, so there was no retry).
 * Dropping the cached mailer before every job gives each job a fresh connection.
 * Bulk jobs that send in a tight loop still reuse theirs within the job.
 */
class FreshSmtpConnectionPerJob
{
    public function handle(JobProcessing $event): void
    {
        $manager = app('mail.manager');

        // Mail::fake() swaps in a fake with no purge(); only the real manager has connections to drop.
        if ($manager instanceof MailManager) {
            $manager->purge();
        }
    }
}
