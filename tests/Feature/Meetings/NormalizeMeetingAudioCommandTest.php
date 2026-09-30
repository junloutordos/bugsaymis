<?php

namespace Tests\Feature\Meetings;

use App\Models\Meetings\Meeting;
use App\Models\User;
use App\Services\Meetings\AudioNormalizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FakeAudioNormalizer;
use Tests\TestCase;

class NormalizeMeetingAudioCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_converts_a_legacy_webm_meeting_in_place(): void
    {
        Storage::fake('s3');
        $this->app->instance(AudioNormalizer::class, new FakeAudioNormalizer());
        Storage::disk('s3')->put('meetings/5/audio.webm', 'WEBM');
        $m = Meeting::create(['organizer_id' => User::factory()->create()->id, 'title' => 'T', 'status' => 'ready',
            'started_at' => now(), 'audio_s3_key' => 'meetings/5/audio.webm']);

        $this->artisan('meetings:normalize-audio', ['meeting' => $m->id])->assertSuccessful();

        $m->refresh();
        $this->assertSame("meetings/{$m->id}/audio.m4a", $m->audio_s3_key);
        $this->assertSame('m4a', $m->audio_format);
        $this->assertSame('M4A(WEBM)', Storage::disk('s3')->get($m->audio_s3_key));
        Storage::disk('s3')->assertMissing('meetings/5/audio.webm');
    }

    public function test_keeps_the_original_when_conversion_fails(): void
    {
        Storage::fake('s3');
        $this->app->instance(AudioNormalizer::class, new FakeAudioNormalizer());
        Storage::disk('s3')->put('meetings/6/audio.webm', 'BAD');
        $m = Meeting::create(['organizer_id' => User::factory()->create()->id, 'title' => 'T', 'status' => 'ready',
            'started_at' => now(), 'audio_s3_key' => 'meetings/6/audio.webm']);

        $this->artisan('meetings:normalize-audio', ['meeting' => $m->id])->assertFailed();

        $this->assertSame('meetings/6/audio.webm', $m->fresh()->audio_s3_key);
        Storage::disk('s3')->assertExists('meetings/6/audio.webm');
    }
}
