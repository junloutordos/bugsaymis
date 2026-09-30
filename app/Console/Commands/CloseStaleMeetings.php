<?php

namespace App\Console\Commands;

use App\Models\Meetings\Meeting;
use App\Services\Meetings\MeetingRecordingService;
use Illuminate\Console\Command;

class CloseStaleMeetings extends Command
{
    protected $signature = 'meetings:close-stale';
    protected $description = 'Close recordings that stopped receiving audio (tab closed / crash) and process what arrived';

    public function handle(MeetingRecordingService $service): int
    {
        $cutoff = now()->subMinutes(config('meetings.stale_minutes'));

        Meeting::where('status', Meeting::STATUS_RECORDING)
            ->where('last_chunk_at', '<', $cutoff)
            ->each(function (Meeting $m) use ($service) {
                $service->finish($m, null, 'interrupted');
                $this->info("Closed stale meeting #{$m->id}");
            });

        return self::SUCCESS;
    }
}
