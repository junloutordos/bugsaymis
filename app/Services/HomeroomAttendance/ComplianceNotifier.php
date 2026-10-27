<?php

namespace App\Services\HomeroomAttendance;

use App\Mail\SubjectAttendanceReminderMail;
use App\Models\User;
use App\Services\NotificationService;
use App\Support\NotifyMail;

/**
 * One delivery path for every compliance nudge — in-app bell, web push and
 * email — so manual reminders, the 5 PM job and escalation digests all reach
 * people the same way. Email failure never blocks the bell/push.
 */
class ComplianceNotifier
{
    /**
     * @param  array<int, string>  $lines  human lines ("Grade 7 - Rizal: Math (Oct 6, Oct 7)")
     */
    public function deliver(User $user, string $title, string $bellStatus, string $lead, array $lines, string $url, string $actionLabel): void
    {
        NotificationService::notifyUser(
            $user,
            $title,
            'Class Record Attendance',
            $bellStatus,
            $url,
            mb_strimwidth(implode(' | ', $lines), 0, 480, '…'),
            'reminders',
        );

        if (! $user->email) {
            return;
        }

        try {
            NotifyMail::to($user, 'reminders')->send(new SubjectAttendanceReminderMail(
                recipientName: $user->name,
                headerTitle:   $title,
                lead:          $lead,
                details:       array_map(fn ($l) => str_contains($l, ': ') ? explode(': ', $l, 2) : ['Not yet logged', $l], $lines),
                actionUrl:     $url,
                actionLabel:   $actionLabel,
            ));
        } catch (\Throwable $e) {
            logger()->error('Compliance reminder email failed', ['user_id' => $user->id, 'error' => $e->getMessage()]);
        }
    }
}
