<?php

namespace App\Services\Meetings;

use App\Jobs\Meetings\TranscribeMeetingJob;
use App\Models\Meetings\Meeting;
use App\Models\Meetings\MeetingSetting;
use Illuminate\Support\Facades\Log;

/** Decides, once the audio is final, whether transcription starts now, waits for a person, or is skipped. */
class MeetingTranscriptionGate
{
    public function __construct(private MeetingQuotaService $quota) {}

    public function route(Meeting $meeting, bool $silent): void
    {
        $s = MeetingSetting::current();
        $minutes = max(1, (int) $meeting->billable_minutes);

        if ($silent) {
            Log::info("Meeting {$meeting->id}: recording treated as silent, not transcribed ({$minutes} min).");
            $meeting->update(['status' => Meeting::STATUS_READY, 'stage' => null, 'audio_purge_after' => Meeting::unapprovedPurgeDate()]);

            return;
        }

        if ($minutes > config('meetings.hard_max_minutes')) {
            $meeting->update([
                'status' => Meeting::STATUS_FAILED, 'stage' => null,
                'error_message' => 'Longer than 4 hours. Split it and upload the parts separately.',
                'audio_purge_after' => Meeting::unapprovedPurgeDate(),
            ]);

            return;
        }

        if ($minutes <= $s->auto_transcribe_max_minutes && $minutes <= $s->per_meeting_max_minutes) {
            try {
                $this->quota->charge($meeting);
                $meeting->update(['status' => Meeting::STATUS_PROCESSING, 'stage' => 'transcribing']);
                TranscribeMeetingJob::dispatch($meeting->id);

                return;
            } catch (MeetingQuotaException $e) {
                // not enough quota for an automatic start: fall through and ask a person
            }
        }

        $meeting->update([
            'status' => Meeting::STATUS_PENDING,
            'stage' => 'awaiting_confirmation',
            'audio_purge_after' => now()->addDays($s->pending_purge_days)->toDateString(),
        ]);
    }
}
