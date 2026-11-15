<?php

namespace App\Services\Calendar;

use App\Jobs\Calendar\PushEventToGoogleJob;
use App\Models\Calendar\CalendarEvent;
use App\Models\Calendar\GoogleCalendarConnection;
use App\Models\User;
use Illuminate\Support\Str;

class GoogleConnectionService
{
    public function __construct(private GoogleCalendarGateway $google) {}

    /** Start the consent flow: remember a CSRF state in the session and return Google's consent URL. */
    public function begin(User $user): string
    {
        $state = Str::random(40);
        session(['calendar_google_state' => $state]);

        return $this->google->authUrl($state, $user->email);
    }

    /** Finish the flow. The Google account must be the user's own @crc.pshs.edu.ph address. */
    public function complete(User $user, string $state, string $code): GoogleCalendarConnection
    {
        $expected = session()->pull('calendar_google_state');
        if (! $expected || ! hash_equals($expected, $state)) {
            throw new \DomainException('The Google sign-in session expired. Please try again.');
        }

        $tokens = $this->google->exchangeCode($code);
        if (! str_contains((string) ($tokens['scope'] ?? ''), 'calendar.events')) {
            throw new \DomainException('Calendar access was not granted. Tick the Calendar permission when Google asks.');
        }
        if (strtolower($tokens['email']) !== strtolower($user->email)) {
            throw new \DomainException('Connect the Google account that matches your Atlas email ('.$user->email.').');
        }

        $connection = GoogleCalendarConnection::updateOrCreate(
            ['user_id' => $user->id],
            [
                'google_email' => $tokens['email'],
                'refresh_token' => $tokens['refresh_token'],
                'access_token' => $tokens['access_token'],
                'expires_at' => now()->addSeconds($tokens['expires_in']),
                'scopes' => $tokens['scope'],
                'sync_token' => null,
                'last_synced_at' => null,
                'status' => 'connected',
                'last_error' => null,
            ]
        );

        $this->pushBacklog($user);

        return $connection;
    }

    /** On (re)connect, push the user's upcoming Atlas-origin events not currently in sync (bounded). */
    private function pushBacklog(User $user): void
    {
        CalendarEvent::where('user_id', $user->id)
            ->where('source', 'atlas')
            ->whereIn('sync_status', ['local_only', 'pending', 'error'])
            ->where('ends_at', '>=', now())
            ->orderBy('starts_at')
            ->limit(200)
            ->pluck('id')
            ->each(fn (int $id) => PushEventToGoogleJob::dispatch($id));
    }

    /**
     * Revoke at Google (best effort), forget the tokens, unlink Atlas-origin events and delete the events
     * that only exist because of the sync. Queued push/delete jobs no-op once the status is not "connected".
     */
    public function disconnect(User $user): void
    {
        $connection = GoogleCalendarConnection::where('user_id', $user->id)->first();
        if (! $connection) {
            return;
        }

        if ($connection->refresh_token) {
            try {
                $this->google->revoke($connection->refresh_token);
            } catch (\Throwable $e) {
                logger()->info('Google calendar revoke failed (ignored)', ['user_id' => $user->id, 'error' => $e->getMessage()]);
            }
        }

        $connection->forceFill([
            'status' => 'disconnected',
            'refresh_token' => null,
            'access_token' => null,
            'expires_at' => null,
            'sync_token' => null,
        ])->save();

        CalendarEvent::where('user_id', $user->id)->where('source', 'google')->delete();
        // Keep google_event_id: after a reconnect the push patches the existing Google copy instead of duplicating it.
        CalendarEvent::where('user_id', $user->id)->whereNotNull('google_event_id')->update(['sync_status' => 'local_only']);
    }

    public function markNeedsReconnect(GoogleCalendarConnection $connection, string $why): void
    {
        $connection->forceFill(['status' => 'needs_reconnect', 'last_error' => mb_substr($why, 0, 500)])->save();
    }

    /** The Calendar API is off for our Google project: not the user's fault, and a later sync retries and heals it. */
    public function markApiUnavailable(GoogleCalendarConnection $connection, string $why): void
    {
        logger()->warning('Google Calendar API unavailable', ['user_id' => $connection->user_id, 'error' => mb_substr($why, 0, 300)]);
        $connection->forceFill(['status' => 'api_unavailable', 'last_error' => mb_substr($why, 0, 500)])->save();
    }
}
