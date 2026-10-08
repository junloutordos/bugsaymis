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
        if (Meeting::where('organizer_id', $organizer->id)->where('source', 'recording')->where('status', Meeting::STATUS_RECORDING)->exists()) {
            throw new MeetingRecordingException('active_exists', 'You already have a recording in progress.');
        }

        $allowed = app(MeetingQuotaService::class)->allowedMinutes($organizer);
        if ($allowed <= 0) {
            throw new MeetingRecordingException('quota_exhausted', 'The monthly transcription allowance is used up, so a new recording cannot be started. Ask an administrator for more minutes.');
        }

        $meeting = DB::transaction(function () use ($organizer, $data, $allowed) {
            $meeting = Meeting::create([
                'organizer_id' => $organizer->id,
                'title' => $data['title'],
                'agenda' => $data['agenda'] ?? null,
                'venue' => $data['venue'] ?? null,
                'language_mode' => $data['language_mode'] ?? Meeting::LANG_MULTI3,
                'status' => Meeting::STATUS_RECORDING,
                'started_at' => now(),
                'last_chunk_at' => now(),
                'consent_attested_at' => now(),
                'max_duration_ms' => $allowed * 60000,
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

    /** Used by uploads; start() keeps its own transactional participant block untouched. */
    public function attachParticipants(Meeting $meeting, User $organizer, array $participantIds): void
    {
        $ids = collect($participantIds)->push($organizer->id)->unique()->values();
        foreach ($ids as $id) {
            MeetingParticipant::create(['meeting_id' => $meeting->id, 'user_id' => $id]);
        }

        // Data Privacy Act: everyone listed is told they are on a recorded meeting.
        User::whereIn('id', $meeting->participants()->where('user_id', '!=', $organizer->id)->pluck('user_id'))
            ->get()
            ->each(fn (User $u) => $u->notify(new RequestStatusNotification(
                'Meeting Recording',
                $meeting->title,
                'You were listed as a participant in a recorded meeting',
                url("/meetings/{$meeting->id}"),
            )));
    }

    /** FileReader data URLs carry the blob's full MIME type incl. parameters ("data:audio/webm;codecs=opus;base64,…"). */
    public static function decodeBase64(string $audioBase64): ?string
    {
        $binary = base64_decode(preg_replace('#^data:[^,]*?;base64,#', '', $audioBase64), true);

        return ($binary === false || $binary === '') ? null : $binary;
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

        $binary = self::decodeBase64($audioBase64);
        if ($binary === null || strlen($binary) > self::MAX_CHUNK_BYTES) {
            throw new MeetingRecordingException('invalid_audio', 'The audio chunk is invalid or too large.');
        }

        $already = (int) $meeting->chunks()->where('seq', '!=', $seq)->sum('duration_ms');
        if ($already + $durationMs > ($meeting->max_duration_ms ?? self::MAX_DURATION_MS)) {
            throw new MeetingRecordingException('max_duration', 'The time limit for this recording was reached.');
        }

        // s3 is configured with 'throw' => false: put() returns false on failure. Acknowledging a chunk that was
        // not stored would make the client delete its only copy.
        $key = $this->chunkKey($meeting, $seq);
        if (Storage::disk('s3')->put($key, $binary) !== true) {
            throw new MeetingRecordingException('storage_failed', 'The audio could not be saved. Please retry.');
        }

        $chunk = MeetingAudioChunk::updateOrCreate(
            ['meeting_id' => $meeting->id, 'seq' => $seq],
            ['s3_key' => $key, 'bytes' => strlen($binary), 'duration_ms' => $durationMs],
        );

        $meeting->update(['last_chunk_at' => now(), 'chunk_count' => $meeting->chunks()->count()]);

        return $chunk;
    }

    /** Client heartbeat: a paused or offline-but-alive recorder must not look abandoned to the stale sweep. */
    public function touch(Meeting $meeting): void
    {
        $alive = Meeting::whereKey($meeting->id)->where('status', Meeting::STATUS_RECORDING)->update(['last_chunk_at' => now()]);
        if (! $alive) {
            throw new MeetingRecordingException('not_recording', 'This meeting is no longer recording.');
        }
    }

    /** Conditional update: exactly one of several racing callers (client /finish, stale sweep, second tab) wins. */
    private function claim(Meeting $meeting, array $attributes): bool
    {
        return Meeting::whereKey($meeting->id)->where('status', Meeting::STATUS_RECORDING)->update($attributes) === 1;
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

        if ($meeting->source === 'upload') {
            if ($gaps !== [] || ! $this->uploadIsComplete($meeting)) {
                return $this->fail($meeting, $reason, 'The upload was incomplete, so nothing was processed. Please upload the files again.', $gaps ?: null);
            }
        }

        // Chunk 0 carries the WebM header; without it the stitched file cannot be decoded.
        if (in_array(0, $gaps, true)) {
            return $this->fail($meeting, $reason, 'The first audio segment is missing, so the recording cannot be processed.', $gaps);
        }

        $won = $this->claim($meeting, [
            'status' => Meeting::STATUS_PROCESSING,
            'stage' => 'stitching',
            'ended_at' => now(),
            'ended_reason' => $reason,
            'duration_ms' => (int) $meeting->chunks()->sum('duration_ms'),
            'gaps' => $gaps ? json_encode($gaps) : null,
            'updated_at' => now(),
        ]);
        if ($won) {
            FinalizeMeetingJob::dispatch($meeting->id);
        }

        return $meeting->refresh();
    }

    /**
     * Every declared file must have arrived byte-for-byte (sum of its pieces == the size the browser declared) with no
     * missing seq. This is the only completeness signal that does not depend on the client: the stale sweep finishes
     * with no expected count, and a tab closed mid-file leaves a gap-free but truncated run of pieces.
     */
    public function uploadIsComplete(Meeting $meeting): bool
    {
        $seqs = $meeting->chunks()->orderBy('seq')->pluck('seq')->all();
        if ($seqs === [] || array_diff(range(0, max($seqs)), $seqs) !== []) {
            return false;
        }

        $received = $meeting->chunks()->selectRaw('file_index, SUM(bytes) as total')->groupBy('file_index')->pluck('total', 'file_index');
        foreach ($meeting->upload_files ?? [] as $file) {
            if ((int) ($received[$file['index']] ?? 0) !== (int) $file['size']) {
                return false;
            }
        }

        return true;
    }

    private function fail(Meeting $meeting, string $reason, string $message, ?array $gaps = null): Meeting
    {
        $this->claim($meeting, [
            'status' => Meeting::STATUS_FAILED,
            'stage' => null,
            'ended_at' => now(),
            'ended_reason' => $reason,
            'gaps' => $gaps ? json_encode($gaps) : null,
            'error_message' => $message,
            'audio_purge_after' => Meeting::unapprovedPurgeDate(),
            'updated_at' => now(),
        ]);

        return $meeting->refresh();
    }
}
