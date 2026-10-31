<?php

namespace App\Console\Commands;

use App\Models\CommitteeMeeting;
use App\Models\User;
use App\Services\NotificationService;
use Illuminate\Console\Command;

/**
 * Bell-notifies every invitee of a scheduled committee meeting that starts within the reminder window
 * (config committees.meeting_reminder_hours). reminder_sent_at makes it idempotent; rescheduling clears it.
 */
class SendCommitteeMeetingReminders extends Command
{
    protected $signature = 'committees:meeting-reminders';
    protected $description = 'Remind committee members of meetings starting within the reminder window';

    public function handle(): int
    {
        $hours = max(1, (int) config('committees.meeting_reminder_hours', 24));

        $meetings = CommitteeMeeting::with(['committee:id,name,revoked_at', 'attendees.user'])
            ->where('status', CommitteeMeeting::STATUS_SCHEDULED)
            ->whereNull('reminder_sent_at')
            ->whereBetween('scheduled_at', [now(), now()->addHours($hours)])
            ->whereHas('committee', fn ($q) => $q->whereNull('revoked_at'))
            ->get();

        foreach ($meetings as $meeting) {
            foreach ($meeting->attendees as $a) {
                if (! $a->user || $a->user->status === 'inactive') {
                    continue;
                }
                try {
                    NotificationService::notifyUser(
                        $a->user, 'Committee Meeting', $meeting->committee->name,
                        'Reminder: ' . $meeting->title . ' — ' . $meeting->scheduled_at->format('M j, g:i A'),
                        route('pm-committees.show', ['committee' => $meeting->committee_id, 'tab' => 'meetings']),
                    );
                } catch (\Throwable $e) {
                    logger()->warning('Committee meeting reminder failed', ['meeting_id' => $meeting->id, 'user_id' => $a->user_id, 'error' => $e->getMessage()]);
                }
            }
            $meeting->update(['reminder_sent_at' => now()]);
            $this->line("Reminder sent: [{$meeting->committee->name}] {$meeting->title}");
        }

        if ($meetings->isEmpty()) {
            $this->line('No committee meetings need a reminder.');
        }

        return self::SUCCESS;
    }
}
