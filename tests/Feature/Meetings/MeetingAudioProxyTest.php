<?php

namespace Tests\Feature\Meetings;

use App\Models\Meetings\Meeting;
use App\Models\Meetings\MeetingAccessLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MeetingAudioProxyTest extends TestCase
{
    use RefreshDatabase;

    private function meetingWithAudio(User $organizer): Meeting
    {
        Storage::fake('s3');
        Storage::disk('s3')->put('meetings/1/audio.webm', '0123456789');
        $m = Meeting::create([
            'organizer_id' => $organizer->id, 'title' => 'T', 'status' => 'ready',
            'started_at' => now(), 'audio_s3_key' => 'meetings/1/audio.webm',
        ]);
        $m->participants()->create(['user_id' => $organizer->id]);

        return $m;
    }

    public function test_full_and_range_responses(): void
    {
        $u = User::factory()->create();
        $m = $this->meetingWithAudio($u);

        $full = $this->actingAs($u)->get(route('meetings.audio', $m->id));
        $full->assertOk()->assertHeader('Accept-Ranges', 'bytes');
        $this->assertSame('0123456789', $full->streamedContent());

        $part = $this->actingAs($u)->get(route('meetings.audio', $m->id), ['Range' => 'bytes=2-5']);
        $part->assertStatus(206)->assertHeader('Content-Range', 'bytes 2-5/10');
        $this->assertSame('2345', $part->streamedContent());

        $this->actingAs($u)->get(route('meetings.audio', $m->id), ['Range' => 'bytes=50-60'])->assertStatus(416);
    }

    public function test_m4a_meetings_are_served_as_audio_mp4_and_are_cacheable(): void
    {
        $u = User::factory()->create();
        Storage::fake('s3');
        Storage::disk('s3')->put('meetings/9/audio.m4a', '0123456789');
        $m = Meeting::create(['organizer_id' => $u->id, 'title' => 'T', 'status' => 'ready', 'started_at' => now(),
            'audio_s3_key' => 'meetings/9/audio.m4a', 'audio_format' => 'm4a']);

        $r = $this->actingAs($u)->get(route('meetings.audio', $m->id));

        $r->assertOk()->assertHeader('Content-Type', 'audio/mp4');
        $this->assertStringContainsString('max-age=3600', $r->headers->get('Cache-Control'));
        $this->assertStringNotContainsString('no-store', $r->headers->get('Cache-Control'));
    }

    public function test_non_participants_get_403_and_purged_audio_gets_404(): void
    {
        $u = User::factory()->create();
        $m = $this->meetingWithAudio($u);

        $this->actingAs(User::factory()->create())->get(route('meetings.audio', $m->id))->assertForbidden();

        $m->update(['audio_s3_key' => null]);
        $this->actingAs($u)->get(route('meetings.audio', $m->id))->assertNotFound();
    }

    public function test_first_fetch_is_audit_logged_once(): void
    {
        $u = User::factory()->create();
        $m = $this->meetingWithAudio($u);

        $this->actingAs($u)->get(route('meetings.audio', $m->id))->streamedContent();
        $this->actingAs($u)->get(route('meetings.audio', $m->id), ['Range' => 'bytes=3-4'])->streamedContent();

        $this->assertSame(1, MeetingAccessLog::where('meeting_id', $m->id)->where('action', 'audio')->count());
    }
}
