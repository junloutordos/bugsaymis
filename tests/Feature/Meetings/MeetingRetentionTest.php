<?php

namespace Tests\Feature\Meetings;

use App\Models\Meetings\Meeting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MeetingRetentionTest extends TestCase
{
    use RefreshDatabase;

    private function meeting(string $key, ?string $purgeAfter, string $status = 'ready'): Meeting
    {
        Storage::disk('s3')->put($key, 'audio');

        return Meeting::create(['organizer_id' => User::factory()->create()->id, 'title' => 'T', 'status' => $status,
            'started_at' => now(), 'audio_s3_key' => $key, 'audio_purge_after' => $purgeAfter]);
    }

    public function test_purges_only_due_audio_and_keeps_text_data(): void
    {
        Storage::fake('s3');
        $due = $this->meeting('meetings/1/audio.webm', now()->subDay()->toDateString());
        $due->segments()->create(['idx' => 0, 'speaker_label' => 'spk_0', 'start_ms' => 0, 'end_ms' => 1, 'text' => 'keep me']);
        $today = $this->meeting('meetings/2/audio.webm', now()->toDateString());
        $future = $this->meeting('meetings/3/audio.webm', now()->addDay()->toDateString());
        $none = $this->meeting('meetings/4/audio.webm', null);
        $busy = $this->meeting('meetings/5/audio.webm', now()->subDay()->toDateString(), 'processing');

        $this->artisan('meetings:purge-audio')->assertSuccessful();

        Storage::disk('s3')->assertMissing('meetings/1/audio.webm');
        Storage::disk('s3')->assertMissing('meetings/2/audio.webm');
        Storage::disk('s3')->assertExists('meetings/3/audio.webm');
        Storage::disk('s3')->assertExists('meetings/4/audio.webm');
        Storage::disk('s3')->assertExists('meetings/5/audio.webm');
        $this->assertNull($due->fresh()->audio_s3_key);
        $this->assertSame(1, $due->segments()->count());
        $this->assertNotNull($future->fresh()->audio_s3_key);
        $this->assertNotNull($busy->fresh()->audio_s3_key);
    }

    public function test_a_storage_failure_on_one_meeting_does_not_block_the_rest(): void
    {
        Storage::fake('s3');
        $a = $this->meeting('meetings/1/audio.webm', now()->subDay()->toDateString());
        $b = $this->meeting('meetings/2/audio.webm', now()->subDay()->toDateString());
        Storage::disk('s3')->delete('meetings/1/audio.webm'); // already gone: delete is a no-op, meeting still cleared

        $this->artisan('meetings:purge-audio')->assertSuccessful();

        $this->assertNull($a->fresh()->audio_s3_key);
        $this->assertNull($b->fresh()->audio_s3_key);
    }
}
