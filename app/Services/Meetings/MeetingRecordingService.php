<?php

namespace App\Services\Meetings;

use App\Jobs\Meetings\FinalizeMeetingJob;
use App\Models\Meetings\Meeting;
use App\Models\Meetings\MeetingAudioChunk;
use App\Models\Meetings\MeetingParticipant;
use App\Models\User;
use App\Notifications\RequestStatusNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class MeetingRecordingService
{
    public const MAX_DURATION_MS = 14_400_000;   // 4 hours
    private const MAX_CHUNK_BYTES = 5_242_880;   // 5 MB decoded — a 30 s Opus chunk is ~120 KB

    public function start(User $organizer, array $data): Meeting
    {
        if (Meeting::where('organizer_id', $organizer->id)->where('status', Meeting::STATUS_RECORDING)->exists()) {
            throw new MeetingRecordingException('active_exists', 'You already have a recording in progress.');
        }

        $meeting = DB::transaction(function () use ($organizer, $data) {
            $meeting = Meeting::create([
                'organizer_id' => $organizer->id,
                'title' => $data['title'],
                'agenda' => $data['agenda'] ?? null,
                'venue' => $data['venue'] ?? null,
                'language_mode' => $data['language_mode'] ?? 'multi',
                'status' => Meeting::STATUS_RECORDING,
                'started_at' => now(),
                'last_chunk_at' => now(),
                'consent_attested_at' => now(),
            ]);

            $ids = collect($data['participant_ids'] ?? [])->push($organizer->id)->unique()->values();
            foreach ($ids as $id) {
                MeetingParticipant::create(['meeting_id' => $meeting->id, 'user_id' => $id]);
            }

            return $meeting;
        });

        // Data Privacy Act: everyone listed is told they are on a recorded meeting.
        User::whereIn('id', $meeting->participants()->where('user_id', '!=', $organizer->id)->pluck('user_id'))
            ->get()
            ->each(fn (User $u) => $u->notify(new RequestStatusNotification(
                'Meeting Recording',
                $meeting->title,
                'You were listed as a participant in a recorded meeting',
                url("/meetings/{$meeting->id}"), // same path as the Task 4 meetings.show route
            )));

        return $meeting;
    }

    public function chunkKey(Meeting $meeting, int $seq): string
    {
        return sprintf('meetings/%d/chunks/%06d.webm', $meeting->id, $seq);
    }

    public function storeChunk(Meeting $meeting, int $seq, string $audioBase64, int $durationMs): MeetingAudioChunk
    {
        if ($meeting->status !== Meeting::STATUS_RECORDING) {
            throw new MeetingRecordingException('not_recording', 'This meeting is no longer recording.');
        }

        $binary = base64_decode(preg_replace('#^data:[^;]+;base64,#', '', $audioBase64), true);
        if ($binary === false || $binary === '' || strlen($binary) > self::MAX_CHUNK_BYTES) {
            throw new MeetingRecordingException('invalid_audio', 'The audio chunk is invalid or too large.');
        }

        $already = (int) $meeting->chunks()->where('seq', '!=', $seq)->sum('duration_ms');
        if ($already + $durationMs > self::MAX_DURATION_MS) {
            throw new MeetingRecordingException('max_duration', 'The 4-hour recording limit was reached.');
        }

        $key = $this->chunkKey($meeting, $seq);
        Storage::disk('s3')->put($key, $binary);

        $chunk = MeetingAudioChunk::updateOrCreate(
            ['meeting_id' => $meeting->id, 'seq' => $seq],
            ['s3_key' => $key, 'bytes' => strlen($binary), 'duration_ms' => $durationMs],
        );

        $meeting->update(['last_chunk_at' => now(), 'chunk_count' => $meeting->chunks()->count()]);

        return $chunk;
    }

    public function finish(Meeting $meeting, ?int $expectedChunks = null, string $reason = 'user_stop'): Meeting
    {
        if ($meeting->status !== Meeting::STATUS_RECORDING) {
            return $meeting; // idempotent: a retried /finish must not restart processing
        }

        $seqs = $meeting->chunks()->orderBy('seq')->pluck('seq')->all();

        if ($seqs === []) {
            return $this->fail($meeting, $reason, 'No audio was received.');
        }

        $expected = $expectedChunks ?? (max($seqs) + 1);
        $gaps = array_values(array_diff(range(0, max($expected, max($seqs) + 1) - 1), $seqs));

        // Chunk 0 carries the WebM header; without it the stitched file cannot be decoded.
        if (in_array(0, $gaps, true)) {
            return $this->fail($meeting, $reason, 'The first audio segment is missing, so the recording cannot be processed.', $gaps);
        }

        $meeting->update([
            'status' => Meeting::STATUS_PROCESSING,
            'stage' => 'stitching',
            'ended_at' => now(),
            'ended_reason' => $reason,
            'duration_ms' => (int) $meeting->chunks()->sum('duration_ms'),
            'gaps' => $gaps ?: null,
        ]);

        FinalizeMeetingJob::dispatch($meeting->id);

        return $meeting->refresh();
    }

    private function fail(Meeting $meeting, string $reason, string $message, ?array $gaps = null): Meeting
    {
        $meeting->update([
            'status' => Meeting::STATUS_FAILED,
            'stage' => null,
            'ended_at' => now(),
            'ended_reason' => $reason,
            'gaps' => $gaps,
            'error_message' => $message,
        ]);

        return $meeting->refresh();
    }
}
