<?php

namespace App\Services\Calendar;

use App\Jobs\Calendar\DeleteGoogleEventJob;
use App\Jobs\Calendar\PushEventToGoogleJob;
use App\Models\Calendar\CalendarEvent;
use App\Models\Calendar\GoogleCalendarConnection;
use App\Models\User;
use App\Services\Impersonation\ImpersonationService;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class PersonalCalendarService
{
    public const COLORS = ['indigo', 'blue', 'emerald', 'amber', 'rose', 'slate'];

    public const CHANNELS = ['in_app', 'email', 'push'];

    public function create(User $user, array $data): CalendarEvent
    {
        $event = DB::transaction(function () use ($user, $data) {
            $event = CalendarEvent::create($this->fields($data) + [
                'user_id' => $user->id,
                'source' => 'atlas',
                'sync_status' => 'local_only',
            ]);
            $this->syncReminders($event, $data['reminders'] ?? []);

            return $event->load('reminders');
        });

        return $this->queuePush($event);
    }

    public function update(CalendarEvent $event, array $data): CalendarEvent
    {
        $event = DB::transaction(function () use ($event, $data) {
            $event->update($this->fields($data));
            $this->syncReminders($event, $data['reminders'] ?? []);

            return $event->load('reminders');
        });

        return $this->queuePush($event);
    }

    public function delete(CalendarEvent $event): void
    {
        $userId = $event->user_id;
        $googleId = $event->google_event_id;

        $event->delete(); // reminders cascade

        if ($googleId && $this->googleLinked($userId)) {
            DeleteGoogleEventJob::dispatch($userId, $googleId);
        }
    }

    /** Queue the Google push when the owner has a live connection (the job re-checks at run time). */
    private function queuePush(CalendarEvent $event): CalendarEvent
    {
        if ($this->googleLinked($event->user_id)) {
            $event->forceFill(['sync_status' => 'pending'])->saveQuietly();
            PushEventToGoogleJob::dispatch($event->id);
        }

        return $event;
    }

    private function googleLinked(int $userId): bool
    {
        return config('services.google_calendar.enabled')
            && GoogleCalendarConnection::where('user_id', $userId)->where('status', 'connected')->exists();
    }

    /** @return Collection<int, CalendarEvent> Events overlapping [$start, $end]. */
    public function inRange(User $user, CarbonInterface $start, CarbonInterface $end): Collection
    {
        $query = CalendarEvent::with('reminders')
            ->where('user_id', $user->id)
            ->where('starts_at', '<=', $end)
            ->where('ends_at', '>', $start);

        // "View as" must never expose the viewed user's Google data: Atlas-origin events only.
        if (app(ImpersonationService::class)->isActive(request())) {
            $query->where('source', '!=', 'google');
        }

        return $query->orderBy('starts_at')->get();
    }

    /**
     * Replace the event's reminders. A reminder whose offset and fire time are unchanged keeps its
     * sent_at; any other starts unsent so a rescheduled event reminds again.
     *
     * @param  array<int, array{minutes_before:int, channels:array<int,string>}>  $reminders
     */
    public function syncReminders(CalendarEvent $event, array $reminders): void
    {
        $existing = $event->reminders()->get();
        $event->reminders()->delete();

        foreach ($reminders as $reminder) {
            $remindAt = $event->starts_at->copy()->subMinutes((int) $reminder['minutes_before']);
            $kept = $existing->first(fn ($r) => $r->minutes_before === (int) $reminder['minutes_before']
                && $r->remind_at->equalTo($remindAt));

            $event->reminders()->create([
                'minutes_before' => (int) $reminder['minutes_before'],
                'channels' => array_values($reminder['channels']),
                'remind_at' => $remindAt,
                'sent_at' => $kept?->sent_at,
            ]);
        }

        $event->unsetRelation('reminders');
    }

    /** FullCalendar event object for a personal / Google-origin event. */
    public function serialize(CalendarEvent $event): array
    {
        $event->loadMissing('reminders');
        $type = $event->source === 'google' ? 'google' : 'personal';
        $editable = ! $event->isRecurringInstance();

        return [
            'id' => 'cal-'.$event->id,
            'title' => $event->title,
            'start' => $event->all_day ? $event->starts_at->toDateString() : $event->starts_at->toIso8601String(),
            'end' => $event->all_day ? $event->ends_at->toDateString() : $event->ends_at->toIso8601String(),
            'allDay' => $event->all_day,
            'type' => $type,
            'url' => null,
            'muted' => false,
            'editable' => $editable,
            'className' => ['cal-'.$type, 'cal-color-'.$event->color],
            'extendedProps' => [
                'event_id' => $event->id,
                'description' => $event->description,
                'location' => $event->location,
                'color' => $event->color,
                'editable' => $editable,
                'sync_status' => $event->sync_status,
                'reminders' => $event->reminders->map(fn ($r) => [
                    'minutes_before' => $r->minutes_before,
                    'channels' => $r->channels,
                ])->values()->all(),
            ],
        ];
    }

    private function fields(array $data): array
    {
        $tz = config('app.timezone');

        return [
            'title' => $data['title'],
            'description' => $data['description'] ?? null,
            'location' => $data['location'] ?? null,
            'starts_at' => Carbon::parse($data['starts_at'])->setTimezone($tz),
            'ends_at' => Carbon::parse($data['ends_at'])->setTimezone($tz),
            'all_day' => (bool) ($data['all_day'] ?? false),
            'color' => $data['color'] ?? 'indigo',
        ];
    }
}
