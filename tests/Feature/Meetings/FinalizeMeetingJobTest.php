<?php

namespace Tests\Feature\Meetings;

use App\Events\Meetings\MeetingStatusChanged;
use App\Jobs\Meetings\FinalizeMeetingJob;
use App\Models\Meetings\Meeting;
use App\Models\User;
use App\Services\Meetings\AudioNormalizer;
use App\Services\Meetings\MeetingRecordingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FakeAudioNormalizer;
use Tests\TestCase;

class FinalizeMeetingJobTest extends TestCase
{
    use RefreshDatabase;

    private function processingMeeting(array $chunks): Meeting
    {
        Storage::fake('s3');
        Queue::fake();
        $svc = app(MeetingRecordingService::class);
        $m = $svc->start(User::factory()->create(), ['title' => 'T']);
        // store out of order to prove ordering comes from seq, not arrival
        foreach (array_reverse($chunks, true) as $seq => $bytes) {
            $svc->storeChunk($m, $seq, base64_encode($bytes), 30000);
        }

        return $svc->finish($m, count($chunks));
    }

    public function test_stitches_chunks_in_seq_order_and_cleans_up(): void
    {
        Event::fake([MeetingStatusChanged::class]);
        $m = $this->processingMeeting([0 => 'AAA', 1 => 'BBB', 2 => 'CCC']);

        (new FinalizeMeetingJob($m->id))->handle();

        $m->refresh();
        $this->assertSame('processing', $m->status);          // transcription follows
        $this->assertSame('transcribing', $m->stage);
        $this->assertSame("meetings/{$m->id}/audio.webm", $m->audio_s3_key);
        $this->assertSame('webm', $m->audio_format);
        $this->assertSame('AAABBBCCC', Storage::disk('s3')->get($m->audio_s3_key));
        $this->assertSame(0, $m->chunks()->count());
        Storage::disk('s3')->assertMissing("meetings/{$m->id}/chunks/000000.webm");
        Queue::assertPushed(\App\Jobs\Meetings\TranscribeMeetingJob::class, fn ($j) => $j->meetingId === $m->id);
        Event::assertDispatched(MeetingStatusChanged::class);
    }

    public function test_recording_is_normalised_to_m4a_when_ffmpeg_works(): void
    {
        $this->app->instance(AudioNormalizer::class, new FakeAudioNormalizer());
        $m = $this->processingMeeting([0 => 'AAA', 1 => 'BBB']);

        (new FinalizeMeetingJob($m->id))->handle();

        $m->refresh();
        $this->assertSame("meetings/{$m->id}/audio.m4a", $m->audio_s3_key);
        $this->assertSame('m4a', $m->audio_format);
        $this->assertSame('M4A(AAABBB)', Storage::disk('s3')->get($m->audio_s3_key));
        $this->assertSame(0, $m->chunks()->count());
    }

    public function test_recording_falls_back_to_the_raw_webm_when_ffmpeg_is_unavailable(): void
    {
        $fake = new FakeAudioNormalizer();
        $fake->isAvailable = false;
        $this->app->instance(AudioNormalizer::class, $fake);
        $m = $this->processingMeeting([0 => 'AAA', 1 => 'BBB']);

        (new FinalizeMeetingJob($m->id))->handle();

        $m->refresh();
        $this->assertSame("meetings/{$m->id}/audio.webm", $m->audio_s3_key);
        $this->assertSame('webm', $m->audio_format);
        $this->assertSame('AAABBB', Storage::disk('s3')->get($m->audio_s3_key));
    }

    public function test_recording_falls_back_to_webm_when_the_conversion_fails(): void
    {
        $this->app->instance(AudioNormalizer::class, new FakeAudioNormalizer());
        $m = $this->processingMeeting([0 => 'BAD-bytes']);

        (new FinalizeMeetingJob($m->id))->handle();

        $this->assertSame('webm', $m->fresh()->audio_format);
    }

    public function test_ignores_meetings_that_are_not_processing(): void
    {
        Storage::fake('s3');
        $m = Meeting::create(['organizer_id' => User::factory()->create()->id, 'title' => 'T', 'status' => 'ready', 'started_at' => now()]);

        (new FinalizeMeetingJob($m->id))->handle();

        $this->assertNull($m->fresh()->audio_s3_key);
    }

    public function test_failed_hook_marks_the_meeting_failed(): void
    {
        $m = $this->processingMeeting([0 => 'AAA']);

        (new FinalizeMeetingJob($m->id))->failed(new \RuntimeException('boom'));

        $this->assertSame('failed', $m->fresh()->status);
        $this->assertNotEmpty($m->fresh()->error_message);
    }

    public function test_stale_sweep_closes_abandoned_recordings_and_processes_what_arrived(): void
    {
        Storage::fake('s3');
        Queue::fake();
        $svc = app(MeetingRecordingService::class);
        $stale = $svc->start(User::factory()->create(), ['title' => 'Abandoned']);
        $svc->storeChunk($stale, 0, base64_encode('AAA'), 30000);
        $stale->update(['last_chunk_at' => now()->subMinutes(11)]);
        $live = $svc->start(User::factory()->create(), ['title' => 'Live']);
        $svc->storeChunk($live, 0, base64_encode('AAA'), 30000);

        $this->artisan('meetings:close-stale')->assertSuccessful();

        $this->assertSame('processing', $stale->fresh()->status);
        $this->assertSame('interrupted', $stale->fresh()->ended_reason);
        $this->assertSame('recording', $live->fresh()->status);
    }

    public function test_a_rerun_after_a_crash_between_storing_the_audio_and_the_gate_picks_up_where_it_stopped(): void
    {
        Queue::fake();
        Storage::fake('s3');
        $m = Meeting::create(['organizer_id' => User::factory()->create()->id, 'title' => 'T', 'status' => 'processing', 'stage' => 'transcribing',
            'started_at' => now(), 'duration_ms' => 30000, 'billable_minutes' => 1, 'audio_s3_key' => 'meetings/1/audio.m4a', 'audio_format' => 'm4a']);

        (new FinalizeMeetingJob($m->id))->handle();

        Queue::assertPushed(\App\Jobs\Meetings\TranscribeMeetingJob::class, fn ($j) => $j->meetingId === $m->id);
        $this->assertSame(1, $m->fresh()->charged_minutes);
    }

    public function test_a_recording_is_billed_by_the_measured_audio_length_not_the_clients_claim(): void
    {
        $fake = new FakeAudioNormalizer();
        $fake->durationScale = 60000;                                  // 1 input byte = 1 minute of audio
        $this->app->instance(AudioNormalizer::class, $fake);
        Storage::fake('s3');
        Queue::fake();
        $svc = app(MeetingRecordingService::class);
        $m = $svc->start(User::factory()->create(), ['title' => 'T']);
        $svc->storeChunk($m, 0, base64_encode(str_repeat('A', 90)), 0);   // a tampered client says 0 ms
        $svc->finish($m, 1);

        (new FinalizeMeetingJob($m->id))->handle();

        $m->refresh();
        $this->assertSame(90, $m->billable_minutes);
        $this->assertSame(5400000, $m->duration_ms);
        $this->assertSame('pending', $m->status);                      // 90 min > the 60-min automatic limit
    }
}
