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

        // Transcript already ingested by an earlier run that crashed before queueing the minutes job.
        if ($meeting->stage === 'minutes' && ! $meeting->transcribe_job_name) {
            GenerateMinutesJob::dispatch($meeting->id);

            return;
        }

        if (! $meeting->transcribe_job_name) {
            $name = $svc->start($meeting);
            $meeting->update(['transcribe_job_name' => $name, 'stage' => 'transcribing']);
            MeetingStatusChanged::safely($meeting->fresh());
            $this->release(30);

            return;
        }

        $jobName = $meeting->transcribe_job_name;
        $state = $svc->poll($jobName);

        if (in_array($state['status'], ['QUEUED', 'IN_PROGRESS'], true)) {
            $this->release(30);

            return;
        }

        if ($state['status'] === 'FAILED') {
            $svc->delete($jobName);
            $this->markFailed($meeting, 'Transcription failed: '.($state['failure'] ?: 'unknown error').'.');

            return;
        }

        $segments = $svc->parse($svc->fetchTranscript($state['uri']));

        // One transaction: transcript + the fact that it has been ingested (job name cleared, stage advanced),
        // so a retry can never poll an AWS job we already deleted, and silence never reaches Bedrock.
        DB::transaction(function () use ($meeting, $segments) {
            $meeting->segments()->delete();
            foreach ($segments as $s) {
                $meeting->segments()->create($s);
            }
            $meeting->update($segments === []
                ? [
                    'transcribe_job_name' => null, 'status' => Meeting::STATUS_READY, 'stage' => null,
                    'audio_purge_after' => Meeting::unapprovedPurgeDate(),
                ]
                : ['transcribe_job_name' => null, 'stage' => 'minutes']);
        });
        $svc->delete($jobName);

        if ($segments !== []) {
            GenerateMinutesJob::dispatch($meeting->id);
        }
        MeetingStatusChanged::safely($meeting->fresh());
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
        // A failed Transcribe job is not billed: give its minutes back to the budget.
        app(\App\Services\Meetings\MeetingQuotaService::class)->release($meeting);
        $meeting->update([
            'status' => Meeting::STATUS_FAILED,
            'stage' => null,
            'error_message' => $message,
            'audio_purge_after' => $meeting->audio_purge_after?->toDateString() ?? Meeting::unapprovedPurgeDate(),
        ]);
        MeetingStatusChanged::safely($meeting->fresh());
    }
}
