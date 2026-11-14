<?php

namespace App\Jobs\Calendar;

use App\Models\Calendar\GoogleCalendarConnection;
use App\Services\Calendar\GoogleSyncService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

class SyncGoogleCalendarJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 100;

    public int $tries = 2;

    public int $uniqueFor = 120;

    public function __construct(public int $userId) {}

    public function uniqueId(): string
    {
        return (string) $this->userId;
    }

    public function handle(GoogleSyncService $sync): void
    {
        $connection = GoogleCalendarConnection::where('user_id', $this->userId)->first();
        if ($connection) {
            $sync->sync($connection);
        }
    }
}
