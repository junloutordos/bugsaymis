<?php

namespace App\Jobs\Meetings;

use App\Events\Meetings\MeetingStatusChanged;
use App\Models\Meetings\Meeting;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Storage;

class FinalizeMeetingJob implements ShouldQueue
{
    use Dispatchable, Queueable;

    public int $tries = 3;
    public int $timeout = 900;

    public function __construct(public int $meetingId) {}

    public function handle(): void
    {
        $meeting = Meeting::find($this->meetingId);
        if (! $meeting || $meeting->status !== Meeting::STATUS_PROCESSING || $meeting->audio_s3_key) {
            return;
        }

        $disk = Storage::disk('s3');
        $tmp = tempnam(sys_get_temp_dir(), 'mtg');

        try {
            $out = fopen($tmp, 'wb');
            $chunks = $meeting->chunks()->orderBy('seq')->get();
            foreach ($chunks as $chunk) {
                fwrite($out, $disk->get($chunk->s3_key));
            }
            fclose($out);

            $key = "meetings/{$meeting->id}/audio.webm";
            $in = fopen($tmp, 'rb');
            $disk->put($key, $in);
            fclose($in);

            foreach ($chunks as $chunk) {
                $disk->delete($chunk->s3_key);
            }
            $meeting->chunks()->delete();

            // Phase 1 ends here; Task 11 replaces this with a hand-off to TranscribeMeetingJob.
            $meeting->update([
                'audio_s3_key' => $key,
                'status' => Meeting::STATUS_READY,
                'stage' => null,
                'audio_purge_after' => now()->addDays(config('meetings.audio_retention_days_unapproved'))->toDateString(),
            ]);
        } finally {
            @unlink($tmp);
        }

        MeetingStatusChanged::dispatch($meeting->fresh());
    }

    public function failed(\Throwable $e): void
    {
        $meeting = Meeting::find($this->meetingId);
        if (! $meeting) {
            return;
        }
        $meeting->update([
            'status' => Meeting::STATUS_FAILED,
            'stage' => null,
            'error_message' => 'The recording could not be assembled. Please try again.',
        ]);
        MeetingStatusChanged::dispatch($meeting->fresh());
    }
}
