<?php

namespace Tests\Feature\Meetings;

use App\Models\Meetings\Meeting;
use App\Models\Meetings\MeetingSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Support\CreatesMeetingUsers;
use Tests\TestCase;

class MeetingQuotaHttpTest extends TestCase
{
    use CreatesMeetingUsers, RefreshDatabase;

    private function used(int $userId, int $minutes): void
    {
        Meeting::create(['organizer_id' => $userId, 'title' => 'old', 'status' => 'ready', 'started_at' => now(),
            'billable_minutes' => $minutes, 'charged_minutes' => $minutes, 'transcribe_started_at' => now()]);
    }

    private function files(): array
    {
        return [['name' => 'a.mp3', 'size' => 5, 'recorded_at' => '2026-10-01T01:00:00Z']];
    }

    public function test_recording_start_is_refused_when_the_user_has_no_minutes_left(): void
    {
        MeetingSetting::current()->update(['user_monthly_minutes' => 50]);
        $u = $this->recorder();
        $this->used($u->id, 50);

        $this->actingAs($u)->postJson(route('meetings.store'), ['title' => 'X', 'consent' => true])
            ->assertStatus(409)->assertJsonPath('code', 'quota_exhausted');
    }

    public function test_recording_start_stores_the_allowance_and_chunks_beyond_it_are_rejected(): void
    {
        Storage::fake('s3');
        MeetingSetting::current()->update(['user_monthly_minutes' => 10]);
        $u = $this->recorder();
        $id = $this->actingAs($u)->postJson(route('meetings.store'), ['title' => 'X', 'consent' => true])->json('id');
        $this->assertSame(600000, Meeting::find($id)->max_duration_ms);   // 10 minutes

        $chunk = fn (int $seq, int $ms) => ['seq' => $seq, 'duration_ms' => $ms, 'audio_base64' => 'data:audio/webm;codecs=opus;base64,'.base64_encode('abc')];
        $this->actingAs($u)->postJson(route('meetings.chunks.store', $id), $chunk(0, 600000))->assertOk();
        $this->actingAs($u)->postJson(route('meetings.chunks.store', $id), $chunk(1, 1000))->assertStatus(422)->assertJsonPath('code', 'max_duration');
    }

    public function test_budget_managers_are_not_blocked_by_exhausted_quota(): void
    {
        MeetingSetting::current()->update(['user_monthly_minutes' => 10, 'campus_monthly_minutes' => 10]);
        $admin = $this->budgetAdmin();
        $this->used($admin->id, 500);

        $this->actingAs($admin)->postJson(route('meetings.store'), ['title' => 'X', 'consent' => true])->assertCreated();
    }

    public function test_upload_start_is_refused_when_the_campus_budget_is_used_up(): void
    {
        MeetingSetting::current()->update(['campus_monthly_minutes' => 20]);
        $this->used($this->recorder()->id, 20);

        $this->actingAs($this->recorder())->postJson(route('meetings.uploads.store'), ['title' => 'U', 'consent' => true, 'files' => $this->files()])
            ->assertStatus(409)->assertJsonPath('code', 'quota_exhausted');
    }

    public function test_quota_endpoint_reports_remaining_minutes_and_idle_settings(): void
    {
        $u = $this->recorder();
        $this->used($u->id, 100);

        $this->actingAs($u)->getJson(route('meetings.quota'))
            ->assertOk()
            ->assertJsonPath('can_record', true)
            ->assertJsonPath('remaining.user', 500)
            ->assertJsonPath('allowed_minutes', 180)
            ->assertJsonPath('idle_minutes', 15)
            ->assertJsonPath('idle_grace_minutes', 2);

        $this->actingAs(\App\Models\User::factory()->create())->getJson(route('meetings.quota'))->assertJsonPath('can_record', false);
    }

    public function test_recording_start_returns_the_time_limit_so_the_client_can_warn_and_stop(): void
    {
        MeetingSetting::current()->update(['user_monthly_minutes' => 12]);

        $this->actingAs($this->recorder())->postJson(route('meetings.store'), ['title' => 'X', 'consent' => true])
            ->assertCreated()->assertJsonPath('max_duration_ms', 720000);
    }
}
