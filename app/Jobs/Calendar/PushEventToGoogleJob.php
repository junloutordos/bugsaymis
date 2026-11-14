<?php

namespace App\Jobs\Calendar;

use App\Models\Calendar\CalendarEvent;
use App\Services\Calendar\Exceptions\GoogleAuthRevokedException;
use App\Services\Calendar\Exceptions\GooglePreconditionFailedException;
use App\Services\Calendar\GoogleCalendarGateway;
use App\Services\Calendar\GoogleConnectionService;
use App\Services\Calendar\GoogleEventMapper;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/** Creates or updates one personal event in the owner's own Google Calendar. */
class PushEventToGoogleJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public function __construct(public int $eventId)
    {
        $this->afterCommit();
    }

    public function backoff(): array
    {
        return [30, 120];
    }

    public function handle(GoogleCalendarGateway $google, GoogleConnectionService $connections): void
    {
        $event = CalendarEvent::find($this->eventId);
        $connection = $event?->user?->calendarConnection;
        if (! $event || ! $connection || ! $connection->isConnected() || ! config('services.google_calendar.enabled')) {
            return;
        }

        $body = (new GoogleEventMapper())->toGoogle($event);

        try {
            try {
                $result = $event->google_event_id
                    ? $google->patch($connection, $event->google_event_id, $body, $event->google_etag)
                    : $google->insert($connection, $body);
            } catch (GooglePreconditionFailedException) {
                // Changed in Google since we last saw it: reapply our edit once without the etag.
                $result = $google->patch($connection, $event->google_event_id, $body, null);
            }
        } catch (GoogleAuthRevokedException $e) {
            $connections->markNeedsReconnect($connection, $e->getMessage());

            return;
        } catch (\Throwable $e) {
            $event->forceFill(['sync_status' => 'error'])->saveQuietly();
            throw $e; // transient: retry with backoff
        }

        $event->forceFill([
            'google_event_id' => $result['id'],
            'google_etag' => $result['etag'] ?? null,
            'google_updated_at' => isset($result['updated']) ? \Illuminate\Support\Carbon::parse($result['updated']) : now(),
            'sync_status' => 'synced',
        ])->saveQuietly();
    }
}
