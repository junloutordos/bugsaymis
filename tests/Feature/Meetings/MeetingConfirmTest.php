<?php

namespace Tests\Feature\Meetings;

use App\Jobs\Meetings\GenerateMinutesJob;
use App\Jobs\Meetings\TranscribeMeetingJob;
use App\Models\Meetings\Meeting;
use App\Models\Meetings\MeetingSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\CreatesMeetingUsers;
use Tests\TestCase;

class MeetingConfirmTest extends TestCase
{
    use CreatesMeetingUsers, RefreshDatabase;

    private function pending(User $u, int $minutes = 90): Meeting
    {
        return Meeting::create([
            'organizer_id' => $u->id, 'title' => 'Long', 'status' => 'pending', 'stage' => 'awaiting_confirmation',
            'started_at' => now(), 'duration_ms' => $minutes * 60000, 'billable_minutes' => $minutes,
            'audio_s3_key' => 'meetings/1/audio.m4a', 'audio_purge_after' => now()->addDays(14)->toDateString(),
        ]);
    }

    public function test_confirming_charges_the_minutes_and_starts_transcription(): void
    {
        Queue::fake();
        $u = $this->recorder();
        $m = $this->pending($u);

        $this->actingAs($u)->post(route('meetings.transcribe', $m->id))->assertRedirect();

        $m->refresh();
        $this->assertSame('processing', $m->status);
        $this->assertSame('transcribing', $m->stage);
        $this->assertSame(90, $m->charged_minutes);
        $this->assertNull($m->audio_purge_after);
        Queue::assertPushed(TranscribeMeetingJob::class);
    }

    public function test_a_user_over_quota_is_refused_but_a_budget_manager_may_confirm(): void
    {
        Queue::fake();
        MeetingSetting::current()->update(['user_monthly_minutes' => 60]);
        $u = $this->recorder();
        $m = $this->pending($u);
        $this->actingAs($u)->post(route('meetings.transcribe', $m->id))->assertStatus(409);
        $this->assertSame('pending', $m->fresh()->status);
        Queue::assertNotPushed(TranscribeMeetingJob::class);

        $admin = $this->budgetAdmin();
        $m2 = $this->pending($admin, 200);                         // also over the 180-min per-meeting max
        $this->actingAs($admin)->post(route('meetings.transcribe', $m2->id))->assertRedirect();
        $this->assertSame('processing', $m2->fresh()->status);
    }

    public function test_only_pending_meetings_owned_by_the_user_can_be_confirmed(): void
    {
        Queue::fake();
        $u = $this->recorder();
        $ready = Meeting::create(['organizer_id' => $u->id, 'title' => 'R', 'status' => 'ready', 'started_at' => now(), 'billable_minutes' => 5, 'audio_s3_key' => 'k']);
        $this->actingAs($u)->post(route('meetings.transcribe', $ready->id))->assertStatus(409);
        $this->actingAs($this->recorder())->post(route('meetings.transcribe', $this->pending($u)->id))->assertForbidden();
    }

    public function test_show_tells_the_page_what_confirming_would_cost_and_whether_it_is_allowed(): void
    {
        MeetingSetting::current()->update(['user_monthly_minutes' => 60]);
        $u = $this->recorder();
        $m = $this->pending($u, 90);
        $m->participants()->create(['user_id' => $u->id]);

        $this->actingAs($u)->get(route('meetings.show', $m->id))->assertInertia(fn ($p) => $p
            ->where('meeting.billable_minutes', 90)
            ->where('meeting.estimated_cost_php', (int) round(90 * 0.024 * 58))
            ->where('meeting.can_confirm', false)
            ->whereType('meeting.quota_note', 'string'));
    }

    public function test_retry_regenerates_minutes_without_charging_when_a_transcript_exists(): void
    {
        Queue::fake();
        $u = $this->recorder();
        $m = Meeting::create(['organizer_id' => $u->id, 'title' => 'F', 'status' => 'failed', 'started_at' => now(), 'billable_minutes' => 30,
            'charged_minutes' => 30, 'transcribe_started_at' => now(), 'audio_s3_key' => 'k']);
        $m->segments()->create(['idx' => 0, 'speaker_label' => 'spk_0', 'start_ms' => 0, 'end_ms' => 1000, 'text' => 'hello', 'confidence' => 0.9]);

        $this->actingAs($u)->post(route('meetings.retry', $m->id))->assertRedirect();

        Queue::assertPushed(GenerateMinutesJob::class);
        Queue::assertNotPushed(TranscribeMeetingJob::class);
        $this->assertSame(30, $m->fresh()->charged_minutes);
    }

    public function test_retry_without_a_transcript_is_quota_checked_and_charged(): void
    {
        Queue::fake();
        $u = $this->recorder();
        $mk = fn () => Meeting::create(['organizer_id' => $u->id, 'title' => 'F', 'status' => 'failed', 'started_at' => now(), 'billable_minutes' => 50, 'audio_s3_key' => 'k']);

        $ok = $mk();
        $this->actingAs($u)->post(route('meetings.retry', $ok->id))->assertRedirect();
        $this->assertSame(50, $ok->fresh()->charged_minutes);
        Queue::assertPushed(TranscribeMeetingJob::class);

        MeetingSetting::current()->update(['user_monthly_minutes' => 60]);   // 50 already used
        $blocked = $mk();
        $this->actingAs($u)->post(route('meetings.retry', $blocked->id))->assertStatus(409);
        $this->assertSame('failed', $blocked->fresh()->status);
    }

    public function test_a_failed_transcription_gives_its_minutes_back(): void
    {
        $u = $this->recorder();
        $m = Meeting::create(['organizer_id' => $u->id, 'title' => 'P', 'status' => 'processing', 'stage' => 'transcribing', 'started_at' => now(),
            'billable_minutes' => 40, 'charged_minutes' => 40, 'transcribe_started_at' => now(), 'audio_s3_key' => 'k']);

        (new TranscribeMeetingJob($m->id))->failed(new \RuntimeException('aws down'));

        $m->refresh();
        $this->assertSame('failed', $m->status);
        $this->assertSame(0, $m->charged_minutes);
    }

    public function test_unconfirmed_audio_is_deleted_when_its_purge_date_passes(): void
    {
        Storage::fake('s3');
        Storage::disk('s3')->put('meetings/9/audio.m4a', 'x');
        $m = Meeting::create(['organizer_id' => $this->recorder()->id, 'title' => 'Old', 'status' => 'pending', 'stage' => 'awaiting_confirmation',
            'started_at' => now()->subDays(20), 'billable_minutes' => 90, 'audio_s3_key' => 'meetings/9/audio.m4a', 'audio_purge_after' => now()->subDay()->toDateString()]);

        $this->artisan('meetings:purge-audio')->assertSuccessful();

        $m->refresh();
        $this->assertSame('failed', $m->status);
        $this->assertNull($m->audio_s3_key);
        $this->assertStringContainsString('Not transcribed in time', $m->error_message);
        Storage::disk('s3')->assertMissing('meetings/9/audio.m4a');
        $this->actingAs(User::find($m->organizer_id))->post(route('meetings.transcribe', $m->id))->assertStatus(409);
    }
}
