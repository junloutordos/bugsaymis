<?php

namespace App\Services;

use App\Models\AMS\Activity;
use Google\Client;
use Google\Service\Calendar;
use Google\Service\Calendar\Event;
use Google\Service\Calendar\EventAttendee;
use Google\Service\Calendar\EventDateTime;
use Google\Service\Exception as GoogleServiceException;
use Illuminate\Support\Carbon;

/**
 * Google Calendar — one event per AMS activity, organized by a fixed CRC
 * mailbox (config('services.google_workspace.calendar_organizer_email')).
 *
 * Uses the same domain-wide-delegation service account as
 * GoogleWorkspaceDirectoryService (setSubject() impersonation), scoped to
 * Calendar::CALENDAR_EVENTS. That scope must be authorized for this
 * service account's Client ID in the Google Admin console (Security > API
 * Controls > Domain-wide Delegation) — a one-time manual step, separate
 * from the Directory API scopes already authorized there.
 */
class GoogleCalendarService
{
    private ?Calendar $calendar = null;
    private string $calendarId = 'primary';

    public function __construct()
    {
        $credentials = config('services.google_workspace.credentials');
        $organizerEmail = config('services.google_workspace.calendar_organizer_email');

        if (! $credentials || ! $organizerEmail) {
            return; // not configured — calls will no-op
        }

        try {
            $client = new Client();
            $client->setAuthConfig($credentials);
            $client->setSubject($organizerEmail);
            $client->addScope(Calendar::CALENDAR_EVENTS);

            $this->calendar = new Calendar($client);
        } catch (\Throwable $e) {
            logger()->warning('GoogleCalendarService: failed to initialize client', [
                'error' => $e->getMessage(),
            ]);
        }
    }

    public function isConfigured(): bool
    {
        return $this->calendar !== null;
    }

    /** Add attendees to the activity's event, creating it first if needed. No-op for an empty list. */
    public function addAttendees(Activity $activity, array $emails): void
    {
        $emails = $this->cleanEmails($emails);
        if (! $this->calendar || ! $emails) {
            return;
        }

        $event = $this->fetchOrCreateEvent($activity);
        if (! $event) {
            return;
        }

        $existing = collect($event->getAttendees() ?? [])->pluck('email')->map('strtolower')->all();
        $toAdd = array_diff(array_map('strtolower', $emails), $existing);
        if (! $toAdd) {
            return;
        }

        $attendees = $event->getAttendees() ?? [];
        foreach ($toAdd as $email) {
            $attendee = new EventAttendee();
            $attendee->setEmail($email);
            $attendees[] = $attendee;
        }
        $event->setAttendees($attendees);

        $this->patchEvent($activity, $event);
    }

    /** Remove attendees from the activity's event. No-op if there's no event yet or the list is empty. */
    public function removeAttendees(Activity $activity, array $emails): void
    {
        $emails = array_map('strtolower', $this->cleanEmails($emails));
        if (! $this->calendar || ! $emails || ! $activity->google_event_id) {
            return;
        }

        $event = $this->getEvent($activity);
        if (! $event) {
            return;
        }

        $remaining = collect($event->getAttendees() ?? [])
            ->reject(fn (EventAttendee $a) => in_array(strtolower($a->getEmail()), $emails, true))
            ->values()
            ->all();

        $event->setAttendees($remaining);
        $this->patchEvent($activity, $event);
    }

    /** Patch the event's title/location/time from the activity's current fields. Used by Move. */
    public function syncSchedule(Activity $activity): void
    {
        if (! $this->calendar || ! $activity->google_event_id) {
            return;
        }

        $event = $this->getEvent($activity);
        if (! $event) {
            return;
        }

        $this->applyActivityDetails($event, $activity);
        $this->patchEvent($activity, $event);
    }

    /** Cancel the event — attendees receive a cancellation notice. Used by Cancel. */
    public function cancelEvent(Activity $activity): void
    {
        if (! $this->calendar || ! $activity->google_event_id) {
            return;
        }

        try {
            $this->calendar->events->delete($this->calendarId, $activity->google_event_id, [
                'sendUpdates' => 'all',
            ]);
        } catch (GoogleServiceException $e) {
            logger()->warning('GoogleCalendarService: cancelEvent failed', [
                'activity_id' => $activity->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function fetchOrCreateEvent(Activity $activity): ?Event
    {
        if ($activity->google_event_id) {
            $event = $this->getEvent($activity);
            if ($event) {
                return $event;
            }
        }

        $event = new Event();
        $this->applyActivityDetails($event, $activity);

        try {
            $created = $this->calendar->events->insert($this->calendarId, $event);
            $activity->forceFill(['google_event_id' => $created->getId()])->save();

            return $created;
        } catch (GoogleServiceException $e) {
            logger()->warning('GoogleCalendarService: event creation failed', [
                'activity_id' => $activity->id,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    private function getEvent(Activity $activity): ?Event
    {
        try {
            return $this->calendar->events->get($this->calendarId, $activity->google_event_id);
        } catch (GoogleServiceException $e) {
            logger()->warning('GoogleCalendarService: fetching event failed', [
                'activity_id' => $activity->id,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    private function patchEvent(Activity $activity, Event $event): void
    {
        try {
            $this->calendar->events->patch($this->calendarId, $event->getId(), $event, [
                'sendUpdates' => 'all',
            ]);
        } catch (GoogleServiceException $e) {
            logger()->warning('GoogleCalendarService: patching event failed', [
                'activity_id' => $activity->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function applyActivityDetails(Event $event, Activity $activity): void
    {
        $event->setSummary($activity->title);
        $event->setLocation($activity->venue);
        $event->setDescription($activity->resource_person ? "Resource person: {$activity->resource_person}" : null);

        $start = Carbon::parse("{$activity->start_date->toDateString()} {$activity->start_time}", 'Asia/Manila');
        $end = Carbon::parse("{$activity->end_date->toDateString()} {$activity->end_time}", 'Asia/Manila');

        $startDateTime = new EventDateTime();
        $startDateTime->setDateTime($start->toRfc3339String());
        $startDateTime->setTimeZone('Asia/Manila');
        $event->setStart($startDateTime);

        $endDateTime = new EventDateTime();
        $endDateTime->setDateTime($end->toRfc3339String());
        $endDateTime->setTimeZone('Asia/Manila');
        $event->setEnd($endDateTime);
    }

    private function cleanEmails(array $emails): array
    {
        return array_values(array_unique(array_filter($emails, fn ($e) => is_string($e) && trim($e) !== '')));
    }
}
