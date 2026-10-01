<?php

namespace Tests\Feature\Meetings;

use App\Jobs\Meetings\FinalizeMeetingJob;
use App\Jobs\Meetings\TranscribeMeetingJob;
use App\Models\Meetings\Meeting;
use App\Models\User;
use App\Services\Meetings\AudioNormalizer;
use App\Services\Meetings\MeetingRecordingService;
use App\Services\Meetings\MeetingUploadService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FakeAudioNormalizer;
use Tests\TestCase;

class FinalizeUploadTest extends TestCase
{
    use RefreshDatabase;

    private FakeAudioNormalizer $fake;

    /** @param array<int,array<int,string>> $files file_index => [piece contents…] */
    private function processingUpload(array $files): Meeting
    {
        Storage::fake('s3');
        Queue::fake();
        $this->fake = new FakeAudioNormalizer();
        $this->app->instance(AudioNormalizer::class, $this->fake);

        $u = User::factory()->create();
        $upload = app(MeetingUploadService::class);
        $m = $upload->start($u, [
            'title' => 'Multi', 'consent' => true,
            'files' => collect($files)->map(fn ($pieces, $i) => ['name' => "f{$i}.mp3", 'size' => strlen(implode('', $files[$i])), 'recorded_at' => '2026-10-01T0'.$i.':00:00Z'])->values()->all(),
        ]);
        $seq = 0;
        foreach ($files as $index => $pieces) {
            foreach ($pieces as $bytes) {
                $upload->storePart($m, $index, $seq++, base64_encode($bytes));
            }
        }

        return app(MeetingRecordingService::class)->finish($m, $seq);
    }

    public function test_files_are_normalised_then_joined_in_file_order_with_offsets(): void
    {
        $m = $this->processingUpload([0 => ['AA', 'AA'], 1 => ['BBBBBB'], 2 => ['CC']]);

        (new FinalizeMeetingJob($m->id))->handle();

        $m->refresh();
        $this->assertSame('processing', $m->status);
        $this->assertSame('m4a', $m->audio_format);
        $this->assertSame("meetings/{$m->id}/audio.m4a", $m->audio_s3_key);
        $this->assertSame('M4A(AAAA)+M4A(BBBBBB)+M4A(CC)', Storage::disk('s3')->get($m->audio_s3_key));
        $this->assertSame(12000, $m->duration_ms);
        $this->assertSame([0, 4000, 10000], array_column($m->upload_files, 'start_ms'));
        $this->assertSame([4000, 6000, 2000], array_column($m->upload_files, 'duration_ms'));
        $this->assertSame(0, $m->chunks()->count());
        Queue::assertPushed(TranscribeMeetingJob::class);
    }

    public function test_single_file_upload_is_not_concatenated(): void
    {
        $m = $this->processingUpload([0 => ['AAAA']]);

        (new FinalizeMeetingJob($m->id))->handle();

        $this->assertSame('M4A(AAAA)', Storage::disk('s3')->get($m->fresh()->audio_s3_key));
    }

    public function test_unreadable_file_fails_the_meeting_by_name_without_retrying(): void
    {
        $m = $this->processingUpload([0 => ['AAAA'], 1 => ['BAD-not-audio']]);

        (new FinalizeMeetingJob($m->id))->handle();   // must NOT throw (no retry loop)

        $m->refresh();
        $this->assertSame('failed', $m->status);
        $this->assertStringContainsString('f1.mp3', $m->error_message);
        $this->assertNull($m->audio_s3_key);
        $this->assertNotNull($m->audio_purge_after);
        Queue::assertNotPushed(TranscribeMeetingJob::class);
    }

    public function test_upload_without_ffmpeg_throws_so_the_queue_retries(): void
    {
        $m = $this->processingUpload([0 => ['AAAA']]);
        $this->fake->isAvailable = false;

        $this->expectException(\RuntimeException::class);
        (new FinalizeMeetingJob($m->id))->handle();
    }

    public function test_embedded_creation_times_are_stored_for_the_order_warning(): void
    {
        $m = $this->processingUpload([0 => ['AAAA'], 1 => ['BBBB']]);
        $this->fake->creationTimes = ['AAAA' => '2026-10-01T10:00:00+00:00', 'BBBB' => '2026-10-01T09:00:00+00:00'];

        (new FinalizeMeetingJob($m->id))->handle();

        $m->refresh();
        $this->assertTrue($m->uploadOrderDiffers());
    }

    public function test_a_timeout_or_runtime_failure_is_retried_not_reported_as_a_bad_file(): void
    {
        $m = $this->processingUpload([0 => ['AAAA']]);
        $this->fake->runtimeFailure = true;

        try {
            (new FinalizeMeetingJob($m->id))->handle();
            $this->fail('the job must rethrow so the queue retries it');
        } catch (\RuntimeException $e) {
            $this->assertSame('processing', $m->fresh()->status);
            $this->assertNull($m->fresh()->error_message);
        }
    }

    public function test_joined_audio_that_does_not_match_the_parts_is_not_accepted(): void
    {
        $m = $this->processingUpload([0 => ['AAAA'], 1 => ['BBBB']]);
        $this->fake->concatDriftMs = -4000;   // e.g. later parts silently dropped by a bad join

        $this->expectException(\RuntimeException::class);
        (new FinalizeMeetingJob($m->id))->handle();
    }

    public function test_a_silent_upload_is_marked_ready_without_transcription(): void
    {
        $m = $this->processingUpload([0 => ['AAAA']]);
        $this->fake->maxVolumeDb = -80.0;

        (new FinalizeMeetingJob($m->id))->handle();

        $this->assertSame('ready', $m->fresh()->status);
        Queue::assertNotPushed(TranscribeMeetingJob::class);
    }

    public function test_a_long_upload_waits_for_confirmation_and_stores_billable_minutes(): void
    {
        $m = $this->processingUpload([0 => [str_repeat('A', 90)]]);
        $this->fake->durationScale = 60000;                 // 1 input byte = 1 minute of audio → 90 minutes

        (new FinalizeMeetingJob($m->id))->handle();

        $m->refresh();
        $this->assertSame('pending', $m->status);
        $this->assertSame(90, $m->billable_minutes);
    }
}
