<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Cache;

/**
 * Decides when the "you have approvals waiting" modal is due: once per user per Manila day, or after a fresh sign-in.
 * Rendering never spends the day. Only markShown(), called by the modal itself once it is actually on screen, does,
 * so MFA, error and print pages, or a modal held back by another one, cannot burn the reminder.
 */
class ApprovalReminderService
{
    /** The summary to show now, or null when nothing is pending or the user already saw the reminder today. */
    public function dueFor(User $user): ?array
    {
        if (Cache::has($this->shownKey($user))) {
            return null;
        }

        // Cached a minute so a signed-in user with nothing pending does not rebuild the inbox on every page.
        return Cache::remember($this->summaryKey($user), 60, fn () => ['summary' => (new ApprovalInboxService($user))->reminderSummary()])['summary'];
    }

    /** The modal opened for this user: do not remind again until tomorrow (Manila). */
    public function markShown(User $user): void
    {
        Cache::put($this->shownKey($user), 1, now('Asia/Manila')->endOfDay());
    }

    public function forgetToday(User $user): void
    {
        Cache::forget($this->shownKey($user));
        Cache::forget($this->summaryKey($user));
    }

    private function shownKey(User $user): string
    {
        return 'approval_reminder.u'.$user->id.'.'.now('Asia/Manila')->toDateString();
    }

    private function summaryKey(User $user): string
    {
        return 'approval_reminder.summary.u'.$user->id;
    }
}
