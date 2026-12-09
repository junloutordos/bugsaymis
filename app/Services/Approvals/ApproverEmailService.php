<?php

namespace App\Services\Approvals;

use App\Mail\ApprovalActionNeededMail;
use App\Models\User;
use App\Services\ApprovalInboxService;
use App\Services\Notifications\NotificationPreferenceService;
use App\Support\NotifyMail;
use Illuminate\Support\Facades\DB;

/**
 * Emails each approver about items that newly appeared in their own inbox: one email per item. Comparing the inbox
 * with what was already sent covers every module and every step, however the item got there.
 */
class ApproverEmailService
{
    private const TABLE = 'approval_email_notices';

    /** Their module already emails the approver at every step. */
    private const COVERED_TYPES = [
        'it_job_requests', 'vehicle_requests', 'service_requests', 'work_requests', 'messengerial_requests',
        'gate_passes', 'leave_cancellations', 'gate_pass_cancellations',
    ];

    /**
     * Roles that carry approval permissions without holding the stage: counting them would email every Administrator
     * and unit head about each leave filed campus-wide.
     */
    private const BLANKET_ROLES = ['Administrator', 'AUH'];

    /** @return array{emailed: int, items: int} */
    public function run(): array
    {
        $result = ['emailed' => 0, 'items' => 0];
        // Switched off, the run still records what arrives, so switching back on never releases a backlog.
        $enabled = (bool) config('approvals.emails_enabled');

        $this->eachEmployee(function (User $user) use (&$result, $enabled) {
            // First time this person is checked: record what is already waiting, send nothing.
            $seen = DB::table(self::TABLE)->where('user_id', $user->id)->where('item_type', 'baseline')->exists();
            $this->notify($user, $enabled && $seen, $result);
            if (! $seen) {
                $this->record($user->id, 'baseline', 0, '');
            }
        });

        return $result;
    }

    /** Who would be told about what, writing and sending nothing. @return array<string, array<string, int>> */
    public function preview(): array
    {
        $out = [];
        $this->eachEmployee(function (User $user) use (&$out) {
            foreach ($this->itemsFor($user) as $tab) {
                $n = count(array_filter($tab['items'], fn ($item) => $this->holdsStage($tab['type'], $item, $user) && ! $this->covered($tab['type'], $item, $user)));
                if ($n) {
                    $out["{$user->name} <{$user->email}>"][$tab['type']] = $n;
                }
            }
        });

        return $out;
    }

    private function eachEmployee(\Closure $work): void
    {
        User::employees()->where('status', '<>', 'inactive')->orderBy('id')->chunkById(50, function ($users) use ($work) {
            foreach ($users as $user) {
                try {
                    $work($user);
                } catch (\Throwable $e) {
                    report($e);
                }
            }
        });
    }

    private function notify(User $user, bool $send, array &$result): void
    {
        foreach ($this->itemsFor($user) as $tab) {
            foreach ($tab['items'] as $item) {
                $result['items']++;
                // Status + filing time (+ a module's own key): a returned and resubmitted item counts as new again.
                $stage = sha1(($item['status'] ?? '').'|'.($item['filed_at'] ?? '').'|'.($item['stage_key'] ?? ''));

                // Recorded before queueing, so a retry or an overlapping run can never send it twice.
                // A delegated item is the delegate's to act on (their own module email went to the approver), so the
                // own-stage and module-covered checks do not apply to it.
                $delegated = isset($item['delegated_for']);
                if (! $this->record($user->id, $tab['type'], $item['id'], $stage) || ! $send || ! $user->email
                    || (! $delegated && (! $this->holdsStage($tab['type'], $item, $user) || $this->covered($tab['type'], $item, $user)))) {
                    continue;
                }

                $category = NotificationPreferenceService::categoryFor($tab['label']);
                if (! NotificationPreferenceService::shouldDeliver($user, $category, 'email')) {
                    continue;
                }
                NotifyMail::to($user, $category)->queue(new ApprovalActionNeededMail($user, $tab['type'], $tab['label'], $item));
                $result['emailed']++;
            }
        }
    }

    private function holdsStage(string $type, array $item, User $user): bool
    {
        // An Administrator may act on any ILA Monitoring Report but is emailed only for the stage they are designated for.
        if ($type === 'ila_monitoring_reports' && $user->isSuperAdmin()) {
            $report = \App\Models\ClassRecord\IlaMonitoringReport::find($item['id']);

            return $report !== null && app(\App\Services\ClassRecord\IlaMonitoringReportService::class)->isDesignatedForCurrentStage($report, $user);
        }

        $permission = match (true) {
            $type === 'leave_applications' && ($item['status'] ?? null) === 'pending' => 'hr.leave.approve',
            $type === 'alp_activities' => 'alp.approve',
            default => null,
        };

        return $permission === null || $user->roles()->whereNotIn('name', self::BLANKET_ROLES)
            ->whereHas('permissions', fn ($q) => $q->where('name', $permission))->exists();
    }

    /** The user's own stages only: an Administrator is not emailed about everything. */
    protected function itemsFor(User $user): array
    {
        return (new ApprovalInboxService($user, personal: true))->getPendingItems();
    }

    public function covered(string $type, array $item, User $user): bool
    {
        if (in_array($type, self::COVERED_TYPES, true)) {
            return true;
        }

        // Facility requests email the Division Chief and the FAD Chief; the GSU Head and OCD stages are silent.
        return $type === 'facility_requests' && match ($item['status'] ?? null) {
            // A chief's own request escalates to the Campus Director, whom the module emails too.
            'Pending' => $user->hasRole('DivisionChief') || $user->hasRole('OCD'),
            'Pending FAD Approval' => str_contains($user->position ?? '', 'FAD'), // the module emails by position
            default => false,
        };
    }

    private function record(int $userId, string $type, int $id, string $stage): bool
    {
        return DB::table(self::TABLE)->insertOrIgnore([
            'user_id' => $userId, 'item_type' => $type, 'item_id' => $id, 'stage' => $stage, 'created_at' => now(),
        ]) === 1;
    }
}
