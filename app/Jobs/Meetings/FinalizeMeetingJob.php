<?php

namespace App\Jobs\Meetings;

use App\Events\Meetings\MeetingStatusChanged;
use App\Models\Meetings\Meeting;
use App\Services\Meetings\AudioNormalizeException;
use App\Services\Meetings\AudioNormalizer;
use App\Services\Meetings\MeetingTranscriptionGate;
use App\Services\Meetings\UnreadableUpload;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class FinalizeMeetingJob implements ShouldQueue
{
    use Dispatchable, Queueable;

    public int $tries = 3;
    public int $timeout = 900;

    public function __construct(public int $meetingId) {}

    /** @var string[] temp files removed in finally */
    private array $temps = [];

    public function handle(): void
    {
        // Only one stitcher per meeting: a second copy must never read chunks a first copy is deleting.
        $lock = Cache::lock("meeting-finalize:{$this->meetingId}", $this->timeout + 60);
        if (! $lock->get()) {
            return;
        }

        try {
            $meeting = Meeting::find($this->meetingId);
            if (! $meeting || $meeting->status !== Meeting::STATUS_PROCESSING) {
                return;
            }
            if ($meeting->audio_s3_key) {
                // An earlier run stored the audio but failed before the transcription gate finished: continue from there
                // instead of leaving the meeting in "processing" forever.
                if ($meeting->stage === 'transcribing' && ! $meeting->transcribe_job_name) {
                    app(MeetingTranscriptionGate::class)->route($meeting->fresh(), false);
                    MeetingStatusChanged::safely($meeting->fresh());
                }

                return;
            }

            // s3 is configured with 'throw' => false: a failed read/write returns null/false instead of
            // throwing. Treat both as errors, and delete the source chunks only after the assembled file is
            // verified — otherwise a transient S3 hiccup would destroy the only copy of the meeting.
            $disk = Storage::disk('s3');
            $chunks = $meeting->chunks()->orderBy('seq')->get();
            $assembled = $this->assemble($disk, $meeting, $chunks);

            $normalizer = app(AudioNormalizer::class);
            [$finalPath, $format, $durationMs, $uploadFiles] = $meeting->isUpload()
                ? $this->buildUpload($meeting, $assembled, $normalizer)
                : $this->buildRecording($assembled[0], $normalizer);

            $key = "meetings/{$meeting->id}/audio.{$format}";
            $in = fopen($finalPath, 'rb');
            $stored = $disk->put($key, $in);
            fclose($in);
            clearstatcache(true, $finalPath);
            if ($stored !== true || $disk->size($key) !== filesize($finalPath)) {
                throw new \RuntimeException("Could not upload the assembled audio for meeting {$meeting->id}.");
            }

            foreach ($chunks as $chunk) {
                $disk->delete($chunk->s3_key);
            }
            $meeting->chunks()->delete();

            $update = ['audio_s3_key' => $key, 'audio_format' => $format, 'stage' => 'transcribing'];
            if ($durationMs !== null) {
                $update['duration_ms'] = $durationMs;
            }
            if ($uploadFiles !== null) {
                $update['upload_files'] = $uploadFiles;
            }
            $update['billable_minutes'] = max(1, (int) ceil(($durationMs ?? (int) $meeting->duration_ms) / 60000));
            $meeting->update($update);

            // Silence is only measurable on the converted file; a raw-WebM fallback is never judged silent.
            $db = $format === 'm4a' ? $normalizer->maxVolumeDb($finalPath) : null;
            $silent = $db !== null && $db < config('meetings.silence_max_volume_db');
            if ($db !== null) {
                Log::info("Meeting {$meeting->id}: max volume {$db} dB".($silent ? ' (silent)' : ''));
            }
            app(MeetingTranscriptionGate::class)->route($meeting->fresh(), $silent);
            MeetingStatusChanged::safely($meeting->fresh());
        } catch (UnreadableUpload $e) {
            $this->failUpload($e->getMessage());
        } finally {
            foreach ($this->temps as $t) {
                @unlink($t);
            }
            $lock->release();
        }
    }

    /** @return array<int,string> file_index => temp path of the concatenated raw pieces */
    private function assemble($disk, Meeting $meeting, $chunks): array
    {
        $assembled = [];
        foreach ($chunks->groupBy('file_index')->sortKeys() as $index => $group) {
            $path = $this->temps[] = tempnam(sys_get_temp_dir(), 'mtg');
            $out = fopen($path, 'wb');
            foreach ($group as $chunk) {
                $data = $disk->get($chunk->s3_key);
                if (! is_string($data)) {
                    fclose($out);
                    throw new \RuntimeException("Could not read audio chunk {$chunk->seq} for meeting {$meeting->id}.");
                }
                fwrite($out, $data);
            }
            fclose($out);
            $assembled[(int) $index] = $path;
        }

        return $assembled;
    }

    /** @return array{0:string,1:string,2:?int,3:?array} path, format, duration (null = keep client value), upload files */
    private function buildRecording(string $raw, AudioNormalizer $normalizer): array
    {
        if ($normalizer->available()) {
            try {
                $out = $this->temps[] = tempnam(sys_get_temp_dir(), 'm4a');
                // Bill by the length the server measured, never by the duration the browser claims.
                $ms = $normalizer->normalize($raw, $out);

                return [$out, 'm4a', $ms, null];
            } catch (AudioNormalizeException $e) {
                Log::warning("Meeting {$this->meetingId}: m4a conversion failed, keeping raw WebM: {$e->getMessage()}");
            }
        }

        return [$raw, 'webm', null, null];
    }

    /** @return array{0:string,1:string,2:int,3:array} */
    private function buildUpload(Meeting $meeting, array $assembled, AudioNormalizer $normalizer): array
    {
        if (! $normalizer->available()) {
            // Not the user's fault: let the queue retry (and surface in failed_jobs) instead of failing the meeting.
            throw new \RuntimeException('ffmpeg is not available on this worker.');
        }

        $files = $meeting->upload_files ?? [];
        $outputs = [];
        $offset = 0;
        foreach ($assembled as $index => $raw) {
            $name = $files[$index]['name'] ?? "file {$index}";
            $creation = $normalizer->creationTime($raw);   // read from the original, before conversion drops tags
            try {
                $out = $this->temps[] = tempnam(sys_get_temp_dir(), 'm4a');
                $ms = $normalizer->normalize($raw, $out);
            } catch (AudioNormalizeException $e) {
                throw new UnreadableUpload("“{$name}” could not be read as audio. Check the file and upload again.", 0, $e);
            }
            $files[$index] = array_merge($files[$index] ?? [], [
                'start_ms' => $offset,
                'duration_ms' => $ms,
                'creation_time' => $creation?->toIso8601String(),
            ]);
            $offset += $ms;
            $outputs[] = $out;
        }

        if (count($outputs) === 1) {
            return [$outputs[0], 'm4a', $offset, array_values($files)];
        }

        $joined = $this->temps[] = tempnam(sys_get_temp_dir(), 'm4a');
        try {
            $total = $normalizer->concat($outputs, $joined);
        } catch (AudioNormalizeException $e) {
            throw new \RuntimeException('Could not join the uploaded files: '.$e->getMessage(), 0, $e);
        }

        // Guard against a join that silently dropped audio: the joined length must match the sum of the parts.
        if (abs($total - $offset) > max(2000, (int) ($offset * 0.05))) {
            throw new \RuntimeException("Joined audio is {$total} ms but its parts add up to {$offset} ms (meeting {$meeting->id}).");
        }

        return [$joined, 'm4a', $total, array_values($files)];
    }

    private function failUpload(string $message): void
    {
        Meeting::whereKey($this->meetingId)->update([
            'status' => Meeting::STATUS_FAILED, 'stage' => null, 'error_message' => $message,
            'audio_purge_after' => Meeting::unapprovedPurgeDate(), 'updated_at' => now(),
        ]);
        $meeting = Meeting::find($this->meetingId);
        if ($meeting) {
            MeetingStatusChanged::safely($meeting);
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
