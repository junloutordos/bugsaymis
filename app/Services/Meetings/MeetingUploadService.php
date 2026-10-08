<?php

namespace App\Services\Meetings;

use App\Models\Meetings\Meeting;
use App\Models\Meetings\MeetingAudioChunk;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class MeetingUploadService
{
    public const MAX_TOTAL_BYTES = 524_288_000;   // 500 MB
    public const MAX_PART_BYTES = 4_194_304;      // 4 MiB decoded; the client sends 3 MiB pieces

    public function __construct(private MeetingRecordingService $recording) {}

    public function start(User $organizer, array $data): Meeting
    {
        if (Meeting::where('organizer_id', $organizer->id)->where('source', 'upload')->where('status', Meeting::STATUS_RECORDING)->exists()) {
            throw new MeetingRecordingException('active_exists', 'You already have an upload in progress. Wait for it to finish, or try again in 10 minutes.');
        }

        if (app(MeetingQuotaService::class)->allowedMinutes($organizer) <= 0) {
            throw new MeetingRecordingException('quota_exhausted', 'The monthly transcription allowance is used up, so a recording cannot be uploaded. Ask an administrator for more minutes.');
        }

        $tz = config('app.timezone');
        $files = collect($data['files'])->values()->map(fn ($f, $i) => [
            'index' => $i,
            'name' => $f['name'],
            'size' => (int) $f['size'],
            'recorded_at' => Carbon::parse($f['recorded_at'])->setTimezone($tz)->toIso8601String(),
        ]);

        if ($files->sum('size') > self::MAX_TOTAL_BYTES) {
            throw new MeetingRecordingException('too_large', 'The files are larger than 500 MB in total.');
        }

        $startedAt = ! empty($data['held_at'])
            ? Carbon::parse($data['held_at'])->setTimezone($tz)
            : $files->map(fn ($f) => Carbon::parse($f['recorded_at']))->min();

        $meeting = DB::transaction(fn () => Meeting::create([
            'organizer_id' => $organizer->id,
            'title' => $data['title'],
            'agenda' => $data['agenda'] ?? null,
            'venue' => $data['venue'] ?? null,
            'language_mode' => $data['language_mode'] ?? Meeting::LANG_MULTI3,
            'source' => 'upload',
            'upload_files' => $files->all(),
            'status' => Meeting::STATUS_RECORDING,   // "receiving parts"
            'started_at' => $startedAt,
            'last_chunk_at' => now(),
            'consent_attested_at' => now(),
        ]));

        $this->recording->attachParticipants($meeting, $organizer, $data['participant_ids'] ?? []);

        return $meeting;
    }

    public function storePart(Meeting $meeting, int $fileIndex, int $seq, string $audioBase64): void
    {
        if ($meeting->source !== 'upload' || $meeting->status !== Meeting::STATUS_RECORDING) {
            throw new MeetingRecordingException('not_recording', 'This upload is no longer accepting files.');
        }
        if ($fileIndex >= count($meeting->upload_files ?? [])) {
            throw new MeetingRecordingException('invalid_part', 'That file is not part of this upload.');
        }

        $binary = MeetingRecordingService::decodeBase64($audioBase64);
        if ($binary === null || strlen($binary) > self::MAX_PART_BYTES) {
            throw new MeetingRecordingException('invalid_audio', 'The file piece is invalid or too large.');
        }

        $already = (int) $meeting->chunks()->where('seq', '!=', $seq)->sum('bytes');
        if ($already + strlen($binary) > self::MAX_TOTAL_BYTES) {
            throw new MeetingRecordingException('too_large', 'The files are larger than 500 MB in total.');
        }

        $key = sprintf('meetings/%d/parts/%06d.bin', $meeting->id, $seq);
        if (Storage::disk('s3')->put($key, $binary) !== true) {   // s3 has throw=false
            throw new MeetingRecordingException('storage_failed', 'The file piece could not be saved. Please retry.');
        }

        MeetingAudioChunk::updateOrCreate(
            ['meeting_id' => $meeting->id, 'seq' => $seq],
            ['file_index' => $fileIndex, 's3_key' => $key, 'bytes' => strlen($binary), 'duration_ms' => 0],
        );
        $meeting->update(['last_chunk_at' => now(), 'chunk_count' => $meeting->chunks()->count()]);
    }
}
