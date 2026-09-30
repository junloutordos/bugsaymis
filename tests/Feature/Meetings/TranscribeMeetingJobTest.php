<?php

namespace Tests\Feature\Meetings;

use App\Events\Meetings\MeetingStatusChanged;
use App\Jobs\Meetings\GenerateMinutesJob;
use App\Jobs\Meetings\TranscribeMeetingJob;
use App\Models\Meetings\Meeting;
use App\Models\User;
use App\Services\Meetings\MeetingTranscriptionService;
use App\Services\Meetings\TranscribeClientFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Tests\TestCase;

class TranscribeMeetingJobTest extends TestCase
{
    use RefreshDatabase;

    private function meeting(array $over = []): Meeting
    {
        return Meeting::create(array_merge([
            'organizer_id' => User::factory()->create()->id, 'title' => 'T', 'status' => 'processing',
            'stage' => 'transcribing', 'started_at' => now(), 'audio_s3_key' => 'meetings/1/audio.webm',
        ], $over));
    }

    private function runJob(Meeting $m, $svc): void
    {
        $job = Mockery::mock(TranscribeMeetingJob::class, [$m->id])->makePartial();
        $job->shouldReceive('release')->byDefault();
        $job->handle($svc);
    }

    public function test_first_run_starts_the_job_and_releases_to_poll(): void
    {
        Event::fake([MeetingStatusChanged::class]);
        $m = $this->meeting();
        $svc = Mockery::mock(MeetingTranscriptionService::class);
        $svc->shouldReceive('start')->once()->andReturn('meeting-1-123');

        $job = Mockery::mock(TranscribeMeetingJob::class, [$m->id])->makePartial();
        $job->shouldReceive('release')->once()->with(30);
        $job->handle($svc);

        $this->assertSame('meeting-1-123', $m->fresh()->transcribe_job_name);
    }

    public function test_in_progress_releases_again(): void
    {
        $m = $this->meeting(['transcribe_job_name' => 'j']);
        $svc = Mockery::mock(MeetingTranscriptionService::class);
        $svc->shouldReceive('poll')->andReturn(['status' => 'IN_PROGRESS', 'uri' => null, 'failure' => null]);

        $job = Mockery::mock(TranscribeMeetingJob::class, [$m->id])->makePartial();
        $job->shouldReceive('release')->once()->with(30);
        $job->handle($svc);

        $this->assertSame('processing', $m->fresh()->status);
    }

    public function test_completed_job_stores_segments_and_hands_off_to_minutes(): void
    {
        Event::fake([MeetingStatusChanged::class]);
        Queue::fake();
        $m = $this->meeting(['transcribe_job_name' => 'j']);
        $json = json_decode(file_get_contents(base_path('tests/Fixtures/meetings/transcribe-multi-diarized.json')), true);
        $real = new MeetingTranscriptionService(Mockery::mock(TranscribeClientFactory::class));
        $svc = Mockery::mock(MeetingTranscriptionService::class);
        $svc->shouldReceive('poll')->andReturn(['status' => 'COMPLETED', 'uri' => 'https://x', 'failure' => null]);
        $svc->shouldReceive('fetchTranscript')->andReturn($json);
        $svc->shouldReceive('parse')->andReturnUsing(fn ($j) => $real->parse($j));
        $svc->shouldReceive('delete')->once()->with('j');

        $this->runJob($m, $svc);

        $m->refresh();
        $this->assertSame('processing', $m->status);
        $this->assertSame('minutes', $m->stage);
        Queue::assertPushed(GenerateMinutesJob::class, fn ($j) => $j->meetingId === $m->id);
        $this->assertSame(2, $m->segments()->count());
        $this->assertSame('spk_0', $m->segments()->first()->speaker_label);
    }

    public function test_silent_recording_becomes_ready_with_no_segments_and_never_drafts_minutes(): void
    {
        Queue::fake();
        $m = $this->meeting(['transcribe_job_name' => 'j']);
        $svc = Mockery::mock(MeetingTranscriptionService::class);
        $svc->shouldReceive('poll')->andReturn(['status' => 'COMPLETED', 'uri' => 'u', 'failure' => null]);
        $svc->shouldReceive('fetchTranscript')->andReturn(['results' => ['items' => []]]);
        $svc->shouldReceive('parse')->andReturn([]);
        $svc->shouldReceive('delete');

        $this->runJob($m, $svc);

        $this->assertSame('ready', $m->fresh()->status);
        $this->assertSame(0, $m->segments()->count());
        Queue::assertNotPushed(GenerateMinutesJob::class);
    }

    public function test_failed_transcription_marks_the_meeting_failed(): void
    {
        $m = $this->meeting(['transcribe_job_name' => 'j']);
        $svc = Mockery::mock(MeetingTranscriptionService::class);
        $svc->shouldReceive('poll')->andReturn(['status' => 'FAILED', 'uri' => null, 'failure' => 'Unsupported format']);
        $svc->shouldReceive('delete');

        $this->runJob($m, $svc);

        $m->refresh();
        $this->assertSame('failed', $m->status);
        $this->assertStringContainsString('Unsupported format', $m->error_message);
    }

    public function test_reingest_replaces_old_segments_instead_of_duplicating(): void
    {
        Queue::fake();
        $m = $this->meeting(['transcribe_job_name' => 'j']);
        $m->segments()->create(['idx' => 0, 'speaker_label' => 'spk_0', 'start_ms' => 0, 'end_ms' => 1, 'text' => 'old']);
        $svc = Mockery::mock(MeetingTranscriptionService::class);
        $svc->shouldReceive('poll')->andReturn(['status' => 'COMPLETED', 'uri' => 'u', 'failure' => null]);
        $svc->shouldReceive('fetchTranscript')->andReturn([]);
        $svc->shouldReceive('parse')->andReturn([['idx' => 0, 'speaker_label' => 'spk_0', 'start_ms' => 0, 'end_ms' => 5, 'text' => 'new', 'confidence' => 0.9, 'language_code' => 'en-US']]);
        $svc->shouldReceive('delete');

        $this->runJob($m, $svc);

        $this->assertSame(['new'], $m->segments()->pluck('text')->all());
    }
}
