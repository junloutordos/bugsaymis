<?php

namespace Tests\Feature\Meetings;

use App\Models\Meetings\Meeting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MeetingAudioColumnsTest extends TestCase
{
    use RefreshDatabase;

    private function meeting(array $extra = []): Meeting
    {
        return Meeting::create(array_merge([
            'organizer_id' => User::factory()->create()->id, 'title' => 'T', 'started_at' => now(),
        ], $extra));
    }

    public function test_defaults_to_a_recording_with_legacy_webm_mime(): void
    {
        $m = $this->meeting()->fresh();
        $this->assertSame('recording', $m->source);
        $this->assertFalse($m->isUpload());
        $this->assertNull($m->audio_format);
        $this->assertSame('audio/webm', $m->audioMime());
    }

    public function test_m4a_mime_and_upload_files_cast(): void
    {
        $m = $this->meeting(['source' => 'upload', 'audio_format' => 'm4a', 'upload_files' => [['index' => 0, 'name' => 'a.mp3']]])->fresh();
        $this->assertTrue($m->isUpload());
        $this->assertSame('audio/mp4', $m->audioMime());
        $this->assertSame('a.mp3', $m->upload_files[0]['name']);
    }

    public function test_upload_order_differs_only_when_every_file_has_a_creation_time_and_order_disagrees(): void
    {
        $m = $this->meeting(['source' => 'upload', 'upload_files' => [
            ['index' => 0, 'creation_time' => '2026-10-01T10:00:00+00:00'],
            ['index' => 1, 'creation_time' => '2026-10-01T09:00:00+00:00'],
        ]]);
        $this->assertTrue($m->uploadOrderDiffers());

        $m->upload_files = [['index' => 0, 'creation_time' => '2026-10-01T09:00:00+00:00'], ['index' => 1, 'creation_time' => '2026-10-01T10:00:00+00:00']];
        $this->assertFalse($m->uploadOrderDiffers());

        $m->upload_files = [['index' => 0, 'creation_time' => '2026-10-01T10:00:00+00:00'], ['index' => 1, 'creation_time' => null]];
        $this->assertFalse($m->uploadOrderDiffers());
    }
}
