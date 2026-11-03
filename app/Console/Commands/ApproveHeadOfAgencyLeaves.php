<?php

namespace App\Console\Commands;

use App\Models\HR\LeaveApplication;
use App\Services\HR\ApprovalService;
use Illuminate\Console\Command;

/**
 * One-off backfill for the Head of Agency (OCD) auto-approval rule.
 *
 * Her leaves that HR has already certified but that are still waiting on a higher
 * stage (hr_verified / auh_verified / forwarded) are approved now. Leaves still
 * 'pending' are left alone: they are approved automatically when HR certifies them.
 */
class ApproveHeadOfAgencyLeaves extends Command
{
    protected $signature = 'leave:approve-head-of-agency {--dry-run : List what would be approved without changing anything}';

    protected $description = 'Approve OCD (Head of Agency) leave applications that HR already certified but are stuck at a later stage';

    public function handle(ApprovalService $approvals): int
    {
        $dry = (bool) $this->option('dry-run');

        $applications = LeaveApplication::with(['user', 'hrOfficer'])
            ->whereIn('status', ['hr_verified', 'auh_verified', 'forwarded'])
            ->whereHas('user.roles', fn ($q) => $q->where('name', 'OCD'))
            ->orderBy('id')
            ->get();

        if ($applications->isEmpty()) {
            $this->info('No Head of Agency leave applications are waiting on a later stage.');

            return self::SUCCESS;
        }

        $done = 0;
        foreach ($applications as $application) {
            $label = "{$application->control_no} ({$application->user?->name}, status {$application->status})";

            if ($application->hr_officer_action !== 'certified') {
                $this->warn("Skipped {$label}: HR has not certified it.");

                continue;
            }

            if ($dry) {
                $this->line("Would approve {$label}");
                $done++;

                continue;
            }

            try {
                $approvals->completeHeadOfAgencyApproval($application, $application->hrOfficer ?? $application->user);
                $approvals->signHeadOfAgencyApproval($application->fresh());
                $this->info("Approved {$label}");
                $done++;
            } catch (\Throwable $e) {
                $this->error("Failed {$label}: {$e->getMessage()}");
            }
        }

        $this->line(($dry ? 'Would approve ' : 'Approved ')."{$done} of {$applications->count()} application(s).");

        return self::SUCCESS;
    }
}
