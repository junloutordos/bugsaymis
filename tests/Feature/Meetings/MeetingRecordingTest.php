<?php

namespace Tests\Feature\Meetings;

use App\Jobs\Meetings\FinalizeMeetingJob;
use App\Models\Meetings\Meeting;
use App\Models\User;
use App\Services\Meetings\MeetingRecordingException;
use App\Services\Meetings\MeetingRecordingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MeetingRecordingTest extends TestCase
{
    use RefreshDatabase;

    public function test_meeting_schema_and_relations_exist(): void
    {
        $organizer = User::factory()->create();
        $guest = User::factory()->create();

        $meeting = Meeting::create([
            'organizer_id' => $organizer->id,
            'title' => 'Faculty Assembly',
            'status' => Meeting::STATUS_RECORDING,
            'started_at' => now(),
            'speaker_names' => ['spk_0' => 'Dir. Reyes'],
        ]);
        $meeting->participants()->create(['user_id' => $guest->id]);

        $this->assertSame([$guest->id], $meeting->attendees()->pluck('users.id')->all());
        $this->assertSame('Dir. Reyes', $meeting->speakerLabel('spk_0'));
        $this->assertSame('Speaker 2', $meeting->speakerLabel('spk_1'));
        $this->assertTrue(Meeting::visibleTo($guest)->whereKey($meeting->id)->exists());
        $this->assertFalse(Meeting::visibleTo(User::factory()->create())->whereKey($meeting->id)->exists());
    }

    private function svc(): MeetingRecordingService
    {
        return app(MeetingRecordingService::class);
    }

    private function started(?User $organizer = null): Meeting
    {
        Storage::fake('s3');
        Queue::fake();

        return $this->svc()->start($organizer ?? User::factory()->create(), ['title' => 'Budget review']);
    }

    private function b64(string $bytes = 'webm-bytes'): string
    {
        return 'data:audio/webm;base64,'.base64_encode($bytes);
    }

    public function test_start_adds_organizer_and_participants_and_blocks_a_second_active_recording(): void
    {
        Storage::fake('s3');
        Queue::fake();
        $organizer = User::factory()->create();
        $guest = User::factory()->create();

        $m = $this->svc()->start($organizer, ['title' => 'Faculty Assembly', 'participant_ids' => [$guest->id]]);

        $this->assertSame('recording', $m->status);
        $this->assertEqualsCanonicalizing([$organizer->id, $guest->id], $m->participants()->pluck('user_id')->all());
        $this->assertNotNull($m->consent_attested_at);

        try {
            $this->svc()->start($organizer, ['title' => 'Second']);
            $this->fail('expected active_exists');
        } catch (MeetingRecordingException $e) {
            $this->assertSame('active_exists', $e->reason);
        }
    }

    public function test_store_chunk_is_idempotent_by_seq(): void
    {
        $m = $this->started();
        $this->svc()->storeChunk($m, 0, $this->b64('AAA'), 30000);
        $this->svc()->storeChunk($m, 0, $this->b64('AAA'), 30000); // retry of the same chunk
        $this->svc()->storeChunk($m, 1, $this->b64('BBB'), 30000);

        $this->assertSame(2, $m->chunks()->count());
        $this->assertSame(2, $m->fresh()->chunk_count);
        Storage::disk('s3')->assertExists($this->svc()->chunkKey($m, 0));
        $this->assertSame('meetings/'.$m->id.'/chunks/000001.webm', $this->svc()->chunkKey($m, 1));
    }

    public function test_store_chunk_rejects_bad_audio_and_finished_meetings_and_over_cap(): void
    {
        $m = $this->started();

        try {
            $this->svc()->storeChunk($m, 0, 'data:audio/webm;base64,***not-base64***', 1000);
            $this->fail('expected invalid_audio');
        } catch (MeetingRecordingException $e) {
            $this->assertSame('invalid_audio', $e->reason);
        }

        try {
            $this->svc()->storeChunk($m, 0, $this->b64(), MeetingRecordingService::MAX_DURATION_MS + 1);
            $this->fail('expected max_duration');
        } catch (MeetingRecordingException $e) {
            $this->assertSame('max_duration', $e->reason);
        }

        $this->svc()->storeChunk($m, 0, $this->b64(), 30000);
        $this->svc()->finish($m, 1);
        try {
            $this->svc()->storeChunk($m->fresh(), 1, $this->b64(), 30000);
            $this->fail('expected not_recording');
        } catch (MeetingRecordingException $e) {
            $this->assertSame('not_recording', $e->reason);
        }
    }

    public function test_finish_records_gaps_and_dispatches_finalize(): void
    {
        $m = $this->started();
        $this->svc()->storeChunk($m, 0, $this->b64(), 30000);
        $this->svc()->storeChunk($m, 2, $this->b64(), 20000); // seq 1 never arrived

        $done = $this->svc()->finish($m, 3);

        $this->assertSame('processing', $done->status);
        $this->assertSame('stitching', $done->stage);
        $this->assertSame([1], $done->gaps);
        $this->assertSame(50000, $done->duration_ms);
        $this->assertSame('user_stop', $done->ended_reason);
        Queue::assertPushed(FinalizeMeetingJob::class, fn ($j) => $j->meetingId === $m->id);
    }

    public function test_finish_fails_when_the_first_chunk_is_missing(): void
    {
        $m = $this->started();
        $this->svc()->storeChunk($m, 1, $this->b64(), 30000); // seq 0 (WebM header) lost

        $done = $this->svc()->finish($m, 2);

        $this->assertSame('failed', $done->status);
        $this->assertStringContainsString('first', $done->error_message);
        Queue::assertNotPushed(FinalizeMeetingJob::class);
    }

    public function test_finish_with_no_audio_fails_and_is_idempotent(): void
    {
        $m = $this->started();
        $done = $this->svc()->finish($m, 0);
        $this->assertSame('failed', $done->status);

        $again = $this->svc()->finish($done->fresh(), 0);
        $this->assertSame('failed', $again->status);
    }

    public function test_finish_without_expected_count_uses_highest_seq(): void
    {
        $m = $this->started();
        $this->svc()->storeChunk($m, 0, $this->b64(), 30000);
        $this->svc()->storeChunk($m, 1, $this->b64(), 30000);

        $done = $this->svc()->finish($m, null, 'interrupted');

        $this->assertSame('processing', $done->status);
        $this->assertNull($done->gaps);
        $this->assertSame('interrupted', $done->ended_reason);
    }

    /** Regression (found in production): a real MediaRecorder blob's data URL carries a codecs parameter. */
    public function test_store_chunk_accepts_the_data_url_a_real_browser_produces(): void
    {
        $m = $this->started();
        $browserUrl = 'data:audio/webm;codecs=opus;base64,'.base64_encode('opus-bytes');

        $chunk = $this->svc()->storeChunk($m, 0, $browserUrl, 30000);

        $this->assertSame(strlen('opus-bytes'), $chunk->bytes);
        $this->assertSame('opus-bytes', Storage::disk('s3')->get($this->svc()->chunkKey($m, 0)));
    }

    public function test_store_chunk_accepts_a_bare_base64_string_and_still_rejects_garbage(): void
    {
        $m = $this->started();

        $this->svc()->storeChunk($m, 0, base64_encode('no-prefix'), 1000);
        $this->assertSame('no-prefix', Storage::disk('s3')->get($this->svc()->chunkKey($m, 0)));

        $this->expectException(MeetingRecordingException::class);
        $this->svc()->storeChunk($m, 1, 'data:audio/webm;codecs=opus;base64,***not base64***', 1000);
    }
}
