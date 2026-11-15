<?php

namespace App\Jobs\Calendar;

use App\Models\Calendar\GoogleCalendarConnection;
use App\Services\Calendar\Exceptions\GoogleApiUnavailableException;
use App\Services\Calendar\Exceptions\GoogleAuthRevokedException;
use App\Services\Calendar\Exceptions\GoogleNotFoundException;
use App\Services\Calendar\GoogleCalendarGateway;
use App\Services\Calendar\GoogleConnectionService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** Deletes an event from the owner's Google Calendar after it was deleted in Atlas. */
class DeleteGoogleEventJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public function __construct(public int $userId, public string $googleEventId)
    {
        $this->afterCommit();
    }

    public function backoff(): array
    {
        return [30, 120];
    }

    public function handle(GoogleCalendarGateway $google, GoogleConnectionService $connections): void
    {
        $connection = GoogleCalendarConnection::where('user_id', $this->userId)->first();
        if (! $connection || ! $connection->isConnected() || ! config('services.google_calendar.enabled')) {
            return;
        }

        try {
            $google->delete($connection, $this->googleEventId);
        } catch (GoogleNotFoundException) {
            // already gone
        } catch (GoogleAuthRevokedException $e) {
            $connections->markNeedsReconnect($connection, $e->getMessage());
        } catch (GoogleApiUnavailableException $e) {
            $connections->markApiUnavailable($connection, $e->getMessage());
        }
    }
}
