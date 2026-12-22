<?php

namespace App\Console\Commands;

use App\Mail\ProductionAlertMail;
use App\Services\ErrorReportService;
use App\Services\Monitoring\ProductionAlertService;
use App\Services\NotificationService;
use App\Services\SystemSettings;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;

class SendErrorAlerts extends Command
{
    protected $signature = 'errors:alert {--dry-run : List what would be sent, without sending}';

    protected $description = 'Email the MIS team about new or repeated server errors and failed jobs';

    public function handle(ProductionAlertService $alerts, ErrorReportService $reports, SystemSettings $settings): int
    {
        $dryRun = (bool) $this->option('dry-run');
        if (! $dryRun && ! $settings->get('notifications.error_alerts')) {
            $this->info('Error alerts are switched off (System Settings, Notifications).');

            return self::SUCCESS;
        }

        ['errors' => $errors, 'jobs' => $jobs, 'keys' => $keys] = $alerts->collect();

        if ($dryRun) {
            foreach ($errors as $e) {
                $this->line(($e['new'] ? 'NEW' : 'REPEATED')." {$e['class']} on {$e['page']} x{$e['count']}");
            }
            foreach ($jobs as $j) {
                $this->line("FAILED JOB {$j['job']} x{$j['count']}");
            }
            $this->info(count($errors).' error(s), '.count($jobs).' failed job(s). Nothing was sent.');

            return self::SUCCESS;
        }

        if ($errors || $jobs) {
            $total = count($errors) + count($jobs);
            $recipients = $reports->misList(['id', 'name', 'email', 'status', 'suspended_at', 'suspended_until'])
                ->filter(fn ($user) => $user->status !== 'inactive' && ! $user->isSuspended() && filled($user->email));
            foreach ($recipients as $user) {
                // Sent here, not queued: a stuck or broken queue must not silence its own alert.
                rescue(fn () => Mail::to($user->email)->send(new ProductionAlertMail($errors, $jobs)));
                rescue(fn () => NotificationService::notifyUser($user, 'Error Alert', 'Production', "{$total} problem(s) need a look", route('error-reports.index')));
            }
        }

        $alerts->markChecked($keys);

        return self::SUCCESS;
    }
}
