<?php

namespace App\Console\Commands;

use App\Jobs\Calendar\SyncGoogleCalendarJob;
use App\Models\Calendar\GoogleCalendarConnection;
use Illuminate\Console\Command;

class SyncGoogleCalendars extends Command
{
    protected $signature = 'calendar:google-sync';

    protected $description = 'Queue a Google Calendar pull for connected users who opened My Calendar in the last 14 days.';

    public function handle(): int
    {
        if (! config('services.google_calendar.enabled')) {
            return self::SUCCESS;
        }

        $count = 0;
        GoogleCalendarConnection::where('status', 'connected')
            ->where('last_opened_at', '>=', now()->subDays(14))
            ->each(function (GoogleCalendarConnection $c) use (&$count) {
                SyncGoogleCalendarJob::dispatch($c->user_id);
                $count++;
            });

        $this->info("Queued {$count} Google calendar sync(s).");

        return self::SUCCESS;
    }
}
