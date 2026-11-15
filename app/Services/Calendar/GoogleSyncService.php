<?php

namespace App\Services\Calendar;

use App\Models\Calendar\CalendarEvent;
use App\Models\Calendar\GoogleCalendarConnection;
use App\Services\Calendar\Exceptions\GoogleApiUnavailableException;
use App\Services\Calendar\Exceptions\GoogleAuthRevokedException;
use App\Services\Calendar\Exceptions\GoogleSyncTokenExpiredException;
use App\Services\Impersonation\ImpersonationService;

/** Google → Atlas: mirrors the user's primary Google calendar into calendar_events (source = google). */
class GoogleSyncService
{
    public const FULL_SYNC_CAP = 2500;

    private const PAGE_SIZE = 250;

    public function __construct(
        private GoogleCalendarGateway $google,
        private GoogleConnectionService $connections,
        private GoogleEventMapper $mapper,
        private ImpersonationService $impersonation,
        private PersonalCalendarService $personal,
    ) {}

    public function sync(GoogleCalendarConnection $connection): void
    {
        if (! config('services.google_calendar.enabled') || ! $connection->canSync() || $this->impersonation->isActive(request())) {
            return;
        }

        try {
            try {
                $this->run($connection, $connection->sync_token);
            } catch (GoogleSyncTokenExpiredException) {
                $connection->forceFill(['sync_token' => null])->save();
                $this->run($connection, null);
            }
        } catch (GoogleAuthRevokedException $e) {
            $this->connections->markNeedsReconnect($connection, $e->getMessage());
        } catch (GoogleApiUnavailableException $e) {
            $this->connections->markApiUnavailable($connection, $e->getMessage());
        }
    }

    private function run(GoogleCalendarConnection $connection, ?string $syncToken): void
    {
        $params = ['singleEvents' => true, 'showDeleted' => true, 'maxResults' => self::PAGE_SIZE];
        if ($syncToken) {
            $params['syncToken'] = $syncToken;
        } else {
            $params['timeMin'] = now()->subDays(30)->toRfc3339String();
            $params['timeMax'] = now()->addDays(365)->toRfc3339String();
        }

        $seen = 0;
        $nextSyncToken = null;
        $pageToken = null;

        do {
            $page = $this->google->list($connection, $params + ($pageToken ? ['pageToken' => $pageToken] : []));

            foreach ($page['items'] as $item) {
                try {
                    $this->apply($connection, $item);
                } catch (\Throwable $e) {
                    // One malformed item must not wedge the sync (the token would never advance).
                    logger()->warning('Google calendar item skipped', ['user_id' => $connection->user_id, 'google_id' => $item['id'] ?? null, 'error' => $e->getMessage()]);
                }
                $seen++;
            }

            $pageToken = $page['nextPageToken'] ?? null;
            $nextSyncToken = $page['nextSyncToken'] ?? null;

            // A capped full sync never reaches the last page, so there is no sync token: the next run is full again.
            if (! $syncToken && $pageToken && $seen >= self::FULL_SYNC_CAP) {
                $pageToken = null;
                $nextSyncToken = null;
            }
        } while ($pageToken);

        $connection->forceFill(['sync_token' => $nextSyncToken, 'last_synced_at' => now(), 'last_error' => null, 'status' => 'connected'])->save();
    }

    private function apply(GoogleCalendarConnection $connection, array $item): void
    {
        $attrs = $this->mapper->fromGoogle($item);
        $existing = CalendarEvent::where('user_id', $connection->user_id)->where('google_event_id', $attrs['google_event_id'])->first();

        if ($attrs['cancelled']) {
            $existing?->delete(); // reminders cascade

            return;
        }

        unset($attrs['cancelled'], $attrs['recurring']);

        if (! $existing) {
            CalendarEvent::create($attrs + [
                'user_id' => $connection->user_id,
                'source' => 'google',
                'sync_status' => 'synced',
                'color' => 'blue',
            ]);

            return;
        }

        // Skip our own push echoing back, and any Google copy that is not newer than what we already hold.
        if ($existing->google_updated_at && $attrs['google_updated_at'] && $attrs['google_updated_at']->lte($existing->google_updated_at)) {
            return;
        }
        // Keep a newer local edit that hasn't reached Google yet; the push job will deliver it.
        if ($existing->source === 'atlas' && $attrs['google_updated_at'] && $existing->updated_at->gt($attrs['google_updated_at'])) {
            return;
        }

        $oldStart = $existing->starts_at->copy();
        $existing->update($attrs + ['sync_status' => 'synced']);

        // Moved in Google: re-time the reminders so they fire for the new start (and not for the old one).
        if (! $existing->starts_at->equalTo($oldStart)) {
            $this->personal->syncReminders($existing, $existing->reminders()->get()
                ->map(fn ($r) => ['minutes_before' => $r->minutes_before, 'channels' => $r->channels])->all());
        }
    }
}
