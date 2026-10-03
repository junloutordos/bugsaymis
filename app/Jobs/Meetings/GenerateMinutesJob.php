<?php

namespace App\Jobs\Meetings;

use App\Events\Meetings\MeetingStatusChanged;
use App\Models\Meetings\Meeting;
use App\Services\Meetings\MeetingMinutesService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;

class GenerateMinutesJob implements ShouldQueue
{
    use Dispatchable, Queueable;

    public int $tries = 2;
    public int $timeout = 900; // one Bedrock call per ~9k transcript characters, then the outline

    public function __construct(public int $meetingId, public string $level = 'detailed') {}

    public function handle(MeetingMinutesService $svc): void
    {
        $meeting = Meeting::find($this->meetingId);
        if (! $meeting || $meeting->status !== Meeting::STATUS_PROCESSING) {
            return;
        }

        $svc->generate($meeting, $this->level);
        $this->finish($meeting, null);
    }

    public function failed(\Throwable $e): void
    {
        $meeting = Meeting::find($this->meetingId);
        if ($meeting && $meeting->status === Meeting::STATUS_PROCESSING) {
            // The transcript is already valuable — never fail the whole meeting because drafting failed.
            $this->finish($meeting, 'Minutes could not be drafted. You can regenerate them.');
        }
    }

    private function finish(Meeting $meeting, ?string $error): void
    {
        $meeting->update([
            'status' => Meeting::STATUS_READY,
            'stage' => null,
            'error_message' => $error,
            'audio_purge_after' => $meeting->audio_purge_after
                ?? now()->addDays(config('meetings.audio_retention_days_unapproved'))->toDateString(),
        ]);
        MeetingStatusChanged::safely($meeting->fresh());
    }
}
