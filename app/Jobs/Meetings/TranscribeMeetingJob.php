<?php

namespace App\Jobs\Meetings;

use App\Events\Meetings\MeetingStatusChanged;
use App\Models\Meetings\Meeting;
use App\Services\Meetings\MeetingTranscriptionService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;

class TranscribeMeetingJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    // Polling uses release(), which counts as an attempt — so attempts are unlimited but bounded by
    // time; real exceptions are capped separately.
    public int $tries = 0;
    public int $maxExceptions = 3;

    public function __construct(public int $meetingId) {}

    public function retryUntil(): \DateTimeInterface
    {
        return now()->addHours(6);
    }

    public function handle(MeetingTranscriptionService $svc): void
    {
        $meeting = Meeting::find($this->meetingId);
        if (! $meeting || $meeting->status !== Meeting::STATUS_PROCESSING || ! $meeting->audio_s3_key) {
            return;
        }

        if (! $meeting->transcribe_job_name) {
            $name = $svc->start($meeting);
            $meeting->update(['transcribe_job_name' => $name, 'stage' => 'transcribing']);
            MeetingStatusChanged::dispatch($meeting->fresh());
            $this->release(30);

            return;
        }

        $state = $svc->poll($meeting->transcribe_job_name);

        if (in_array($state['status'], ['QUEUED', 'IN_PROGRESS'], true)) {
            $this->release(30);

            return;
        }

        if ($state['status'] === 'FAILED') {
            $svc->delete($meeting->transcribe_job_name);
            $this->markFailed($meeting, 'Transcription failed: '.($state['failure'] ?: 'unknown error').'.');

            return;
        }

        $segments = $svc->parse($svc->fetchTranscript($state['uri']));

        DB::transaction(function () use ($meeting, $segments) {
            $meeting->segments()->delete();
            foreach ($segments as $s) {
                $meeting->segments()->create($s);
            }
        });
        $svc->delete($meeting->transcribe_job_name);

        if ($segments === []) {
            // Silence: nothing to summarize — never call Bedrock.
            $meeting->update([
                'status' => Meeting::STATUS_READY, 'stage' => null,
                'audio_purge_after' => now()->addDays(config('meetings.audio_retention_days_unapproved'))->toDateString(),
            ]);
        } else {
            $meeting->update(['stage' => 'minutes']);
            GenerateMinutesJob::dispatch($meeting->id);
        }
        MeetingStatusChanged::dispatch($meeting->fresh());
    }

    public function failed(\Throwable $e): void
    {
        $meeting = Meeting::find($this->meetingId);
        if ($meeting && $meeting->status === Meeting::STATUS_PROCESSING) {
            $this->markFailed($meeting, 'The transcription could not be completed. You can retry it.');
        }
    }

    private function markFailed(Meeting $meeting, string $message): void
    {
        $meeting->update(['status' => Meeting::STATUS_FAILED, 'stage' => null, 'error_message' => $message]);
        MeetingStatusChanged::dispatch($meeting->fresh());
    }
}
