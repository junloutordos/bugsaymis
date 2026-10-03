<?php

namespace Tests\Feature\Meetings;

use App\Jobs\Meetings\GenerateMinutesJob;
use App\Models\Meetings\Meeting;
use App\Models\User;
use App\Services\Meetings\MeetingMinutesService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class GenerateMinutesJobTest extends TestCase
{
    use RefreshDatabase;

    private function processing(): Meeting
    {
        return Meeting::create(['organizer_id' => User::factory()->create()->id, 'title' => 'T', 'status' => 'processing',
            'stage' => 'minutes', 'started_at' => now(), 'audio_s3_key' => 'k']);
    }

    public function test_success_makes_the_meeting_ready_and_sets_unapproved_retention(): void
    {
        $m = $this->processing();
        $svc = Mockery::mock(MeetingMinutesService::class);
        $svc->shouldReceive('generate')->once()->with(Mockery::on(fn ($x) => $x->id === $m->id), 'detailed')->andReturn(null);

        (new GenerateMinutesJob($m->id))->handle($svc);

        $m->refresh();
        $this->assertSame('ready', $m->status);
        $this->assertNull($m->stage);
        $this->assertNull($m->error_message);
        $this->assertTrue($m->audio_purge_after->isSameDay(now()->addDays(30)));
    }

    public function test_failure_keeps_the_transcript_and_still_marks_the_meeting_ready_with_a_note(): void
    {
        $m = $this->processing();

        (new GenerateMinutesJob($m->id))->failed(new \RuntimeException('bedrock down'));

        $m->refresh();
        $this->assertSame('ready', $m->status);
        $this->assertStringContainsString('regenerate', $m->error_message);
    }

    public function test_it_does_not_touch_meetings_that_are_not_processing(): void
    {
        $m = $this->processing();
        $m->update(['status' => 'failed']);
        $svc = Mockery::mock(MeetingMinutesService::class);
        $svc->shouldNotReceive('generate');

        (new GenerateMinutesJob($m->id))->handle($svc);

        $this->assertSame('failed', $m->fresh()->status);
    }
}
