<?php

namespace App\Jobs\Meetings;

use App\Events\Meetings\MeetingStatusChanged;
use App\Models\Meetings\Meeting;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

class FinalizeMeetingJob implements ShouldQueue
{
    use Dispatchable, Queueable;

    public int $tries = 3;
    public int $timeout = 900;

    public function __construct(public int $meetingId) {}

    public function handle(): void
    {
        // Only one stitcher per meeting: a second copy must never read chunks a first copy is deleting.
        $lock = Cache::lock("meeting-finalize:{$this->meetingId}", $this->timeout + 60);
        if (! $lock->get()) {
            return;
        }

        $tmp = null;
        try {
            $meeting = Meeting::find($this->meetingId);
            if (! $meeting || $meeting->status !== Meeting::STATUS_PROCESSING || $meeting->audio_s3_key) {
                return;
            }

            // s3 is configured with 'throw' => false: a failed read/write returns null/false instead of
            // throwing. Treat both as errors, and delete the source chunks only after the assembled file is
            // verified — otherwise a transient S3 hiccup would destroy the only copy of the meeting.
            $disk = Storage::disk('s3');
            $tmp = tempnam(sys_get_temp_dir(), 'mtg');
            $out = fopen($tmp, 'wb');
            $chunks = $meeting->chunks()->orderBy('seq')->get();
            $expectedBytes = 0;
            foreach ($chunks as $chunk) {
                $data = $disk->get($chunk->s3_key);
                if (! is_string($data)) {
                    fclose($out);
                    throw new \RuntimeException("Could not read audio chunk {$chunk->seq} for meeting {$meeting->id}.");
                }
                $expectedBytes += strlen($data);
                fwrite($out, $data);
            }
            fclose($out);

            $key = "meetings/{$meeting->id}/audio.webm";
            $in = fopen($tmp, 'rb');
            $stored = $disk->put($key, $in);
            fclose($in);
            if ($stored !== true || $disk->size($key) !== $expectedBytes) {
                throw new \RuntimeException("Could not upload the assembled audio for meeting {$meeting->id}.");
            }

            foreach ($chunks as $chunk) {
                $disk->delete($chunk->s3_key);
            }
            $meeting->chunks()->delete();

            $meeting->update(['audio_s3_key' => $key, 'stage' => 'transcribing']);
            TranscribeMeetingJob::dispatch($meeting->id);
            MeetingStatusChanged::safely($meeting->fresh());
        } finally {
            if ($tmp) {
                @unlink($tmp);
            }
            $lock->release();
        }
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
            'audio_purge_after' => $meeting->audio_purge_after?->toDateString() ?? Meeting::unapprovedPurgeDate(),
        ]);
        MeetingStatusChanged::safely($meeting->fresh());
    }
}
