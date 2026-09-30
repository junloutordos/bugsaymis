<?php

namespace App\Jobs\Meetings;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;

class FinalizeMeetingJob implements ShouldQueue
{
    use Dispatchable, Queueable;

    public function __construct(public int $meetingId) {}

    public function handle(): void
    {
        // Implemented in Task 5.
    }
}
