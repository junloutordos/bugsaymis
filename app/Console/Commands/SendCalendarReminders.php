<?php

namespace App\Console\Commands;

use App\Mail\CalendarReminderMail;
use App\Models\Calendar\CalendarEvent;
use App\Models\Calendar\CalendarEventReminder;
use App\Services\NotificationService;
use App\Support\NotifyMail;
use Illuminate\Console\Command;

class SendCalendarReminders extends Command
{
    protected $signature = 'calendar:send-reminders';

    protected $description = 'Deliver due My Calendar event reminders (in-app, push, email).';

    /** Reminders older than this are dropped silently so an outage never causes a burst. */
    private const GRACE_MINUTES = 15;

    public function handle(): int
    {
        $sent = 0;

        CalendarEventReminder::with('event.user')
            ->whereNull('sent_at')
            ->where('remind_at', '<=', now())
            ->orderBy('remind_at')
            ->limit(500)
            ->get()
            ->each(function (CalendarEventReminder $reminder) use (&$sent) {
                // Claim first: a concurrent run (or a retry) that loses the race sends nothing.
                $claimed = CalendarEventReminder::whereKey($reminder->id)->whereNull('sent_at')->update(['sent_at' => now()]);
                if (! $claimed || $reminder->remind_at->lt(now()->subMinutes(self::GRACE_MINUTES))) {
                    return;
                }

                try {
                    $this->deliver($reminder);
                    $sent++;
                } catch (\Throwable $e) {
                    logger()->warning('calendar:send-reminders failed', ['reminder_id' => $reminder->id, 'error' => $e->getMessage()]);
                }
            });

        $this->info("Sent {$sent} calendar reminder(s).");

        return self::SUCCESS;
    }

    private function deliver(CalendarEventReminder $reminder): void
    {
        $event = $reminder->event;
        $user = $event?->user;
        if (! $event || ! $user) {
            return;
        }

        $when = $this->when($event);
        $url = route('calendar.index');
        $channels = $reminder->channels ?? [];

        // In-app and push share one call (NotificationService handles preferences, DND and push).
        if (array_intersect($channels, ['in_app', 'push'])) {
            NotificationService::notifyUser($user, 'Calendar Reminder', $event->title, "Starts {$when}", $url, $event->location);
        }

        if (in_array('email', $channels, true) && $user->email) {
            $details = array_filter([['When', $when], $event->location ? ['Where', $event->location] : null]);
            NotifyMail::to($user, 'calendar')->queue(new CalendarReminderMail(
                recipientName: $user->name,
                headerTitle: $event->title,
                lead: "Your calendar event starts {$when}.",
                details: array_values($details),
                actionUrl: $url,
            ));
        }
    }

    private function when(CalendarEvent $event): string
    {
        return $event->all_day
            ? $event->starts_at->format('D, M j').' (all day)'
            : $event->starts_at->format('D, M j').' at '.$event->starts_at->format('g:i A');
    }
}
