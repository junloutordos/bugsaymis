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

    /** @return array{emailed: int, items: int} */
    public function run(): array
    {
        $result = ['emailed' => 0, 'items' => 0];
        if (! config('approvals.emails_enabled')) {
            return $result;
        }

        // The first run only records what is already waiting, so nobody gets the whole backlog at once.
        $baseline = ! DB::table(self::TABLE)->where('item_type', 'baseline')->exists();

        User::employees()->where('status', '<>', 'inactive')->orderBy('id')->chunkById(50, function ($users) use (&$result, $baseline) {
            foreach ($users as $user) {
                try {
                    $this->notify($user, $baseline, $result);
                } catch (\Throwable $e) {
                    report($e);
                }
            }
        });

        if ($baseline) {
            $this->record(0, 'baseline', 0, '');
        }

        return $result;
    }

    private function notify(User $user, bool $baseline, array &$result): void
    {
        foreach ($this->itemsFor($user) as $tab) {
            foreach ($tab['items'] as $item) {
                $result['items']++;
                // Status + filing time: a returned and resubmitted item counts as new again.
                $stage = sha1(($item['status'] ?? '').'|'.($item['filed_at'] ?? ''));

                // Recorded before queueing, so a retry or an overlapping run can never send it twice.
                if (! $this->record($user->id, $tab['type'], $item['id'], $stage) || $baseline
                    || ! $user->email || $this->covered($tab['type'], $item, $user)) {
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
            'Pending' => $user->hasRole('DivisionChief'),
            'Pending FAD Approval' => $user->hasRole('FAD Chief') || str_contains($user->position ?? '', 'FAD'),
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
