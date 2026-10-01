<?php

namespace Tests\Feature\Meetings;

use App\Jobs\Meetings\TranscribeMeetingJob;
use App\Models\Meetings\Meeting;
use App\Models\Meetings\MeetingSetting;
use App\Services\Meetings\MeetingTranscriptionGate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Support\CreatesMeetingUsers;
use Tests\TestCase;

class MeetingTranscriptionGateTest extends TestCase
{
    use CreatesMeetingUsers, RefreshDatabase;

    private function meeting(int $minutes, ?int $organizerId = null): Meeting
    {
        return Meeting::create([
            'organizer_id' => $organizerId ?? $this->recorder()->id, 'title' => 'T', 'status' => 'processing', 'stage' => 'transcribing',
            'started_at' => now(), 'duration_ms' => $minutes * 60000, 'billable_minutes' => $minutes, 'audio_s3_key' => 'meetings/1/audio.m4a',
        ]);
    }

    private function route(Meeting $m, bool $silent = false): Meeting
    {
        app(MeetingTranscriptionGate::class)->route($m, $silent);

        return $m->fresh();
    }

    public function test_a_short_meeting_within_quota_is_charged_and_transcribed_automatically(): void
    {
        Queue::fake();
        $m = $this->route($this->meeting(45));

        $this->assertSame('processing', $m->status);
        $this->assertSame('transcribing', $m->stage);
        $this->assertSame(45, $m->charged_minutes);
        Queue::assertPushed(TranscribeMeetingJob::class, fn ($j) => $j->meetingId === $m->id);
    }

    public function test_a_meeting_over_the_auto_limit_waits_for_confirmation(): void
    {
        Queue::fake();
        $m = $this->route($this->meeting(90));

        $this->assertSame('pending', $m->status);
        $this->assertSame('awaiting_confirmation', $m->stage);
        $this->assertSame(0, $m->charged_minutes);
        $this->assertSame(now()->addDays(14)->toDateString(), $m->audio_purge_after->toDateString());
        Queue::assertNotPushed(TranscribeMeetingJob::class);
    }

    public function test_a_short_meeting_waits_when_the_users_quota_is_short(): void
    {
        Queue::fake();
        MeetingSetting::current()->update(['user_monthly_minutes' => 30]);

        $this->assertSame('pending', $this->route($this->meeting(45))->status);
        Queue::assertNotPushed(TranscribeMeetingJob::class);
    }

    public function test_a_silent_recording_is_never_transcribed(): void
    {
        Queue::fake();
        $m = $this->route($this->meeting(10), true);

        $this->assertSame('ready', $m->status);
        $this->assertNull($m->stage);
        $this->assertSame(0, $m->charged_minutes);
        $this->assertNotNull($m->audio_purge_after);
        Queue::assertNotPushed(TranscribeMeetingJob::class);
    }

    public function test_audio_over_the_transcribe_limit_fails_with_a_clear_message(): void
    {
        Queue::fake();
        $m = $this->route($this->meeting(241));

        $this->assertSame('failed', $m->status);
        $this->assertStringContainsString('4 hours', $m->error_message);
        Queue::assertNotPushed(TranscribeMeetingJob::class);
    }
}
