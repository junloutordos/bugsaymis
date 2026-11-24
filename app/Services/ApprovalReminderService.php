<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Cache;

/** Decides when the "you have approvals waiting" modal is due: once per user per Manila day, or after a fresh sign-in. */
class ApprovalReminderService
{
    /** The summary to show now, or null when nothing is pending or the user was already reminded today. */
    public function dueFor(User $user): ?array
    {
        if (Cache::has($this->key($user))) {
            return null;
        }

        $summary = (new ApprovalInboxService($user))->reminderSummary();
        if ($summary === null) {
            return null; // nothing waiting: leave today's reminder unused
        }

        return Cache::add($this->key($user), 1, now('Asia/Manila')->endOfDay()) ? $summary : null;
    }

    public function forgetToday(User $user): void
    {
        Cache::forget($this->key($user));
    }

    private function key(User $user): string
    {
        return 'approval_reminder.u'.$user->id.'.'.now('Asia/Manila')->toDateString();
    }
}
