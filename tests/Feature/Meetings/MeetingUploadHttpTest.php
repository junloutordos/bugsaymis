<?php

namespace Tests\Feature\Meetings;

use App\Jobs\Meetings\FinalizeMeetingJob;
use App\Models\Meetings\Meeting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MeetingUploadHttpTest extends TestCase
{
    use RefreshDatabase;

    private function payload(array $extra = []): array
    {
        return array_merge([
            'title' => 'Quarterly review', 'consent' => true,
            'files' => [
                ['name' => 'part1.mp3', 'size' => 6, 'recorded_at' => '2026-10-01T01:00:00Z'],
                ['name' => 'part2.m4a', 'size' => 3, 'recorded_at' => '2026-10-01T03:00:00Z'],
            ],
        ], $extra);
    }

    private function part(int $fileIndex, int $seq, string $bytes = 'xyz'): array
    {
        return ['file_index' => $fileIndex, 'seq' => $seq, 'audio_base64' => 'data:audio/mpeg;base64,'.base64_encode($bytes)];
    }

    public function test_start_creates_an_upload_meeting_with_the_confirmed_file_order(): void
    {
        $u = User::factory()->create();
        $id = $this->actingAs($u)->postJson(route('meetings.uploads.store'), $this->payload())->assertCreated()->json('id');

        $m = Meeting::findOrFail($id);
        $this->assertSame('upload', $m->source);
        $this->assertSame('recording', $m->status);
        $this->assertSame(['part1.mp3', 'part2.m4a'], array_column($m->upload_files, 'name'));
        $this->assertSame([0, 1], array_column($m->upload_files, 'index'));
        // started_at = earliest recorded_at, stored in the app timezone
        $this->assertSame('2026-10-01 01:00:00', $m->started_at->copy()->utc()->format('Y-m-d H:i:s'));
        $this->assertTrue($m->participants()->where('user_id', $u->id)->exists());
    }

    public function test_validation_rejects_bad_files(): void
    {
        $u = User::factory()->create();
        $this->actingAs($u)->postJson(route('meetings.uploads.store'), $this->payload(['files' => []]))->assertStatus(422);
        $this->actingAs($u)->postJson(route('meetings.uploads.store'), $this->payload(['consent' => false]))->assertStatus(422);
        $this->actingAs($u)->postJson(route('meetings.uploads.store'), $this->payload(['files' => [['name' => 'notes.txt', 'size' => 5, 'recorded_at' => '2026-10-01T01:00:00Z']]]))->assertStatus(422);
        $this->actingAs($u)->postJson(route('meetings.uploads.store'), $this->payload(['files' => [['name' => 'a.mp3', 'size' => 0, 'recorded_at' => '2026-10-01T01:00:00Z']]]))->assertStatus(422);
        $tooMany = array_fill(0, 21, ['name' => 'a.mp3', 'size' => 5, 'recorded_at' => '2026-10-01T01:00:00Z']);
        $this->actingAs($u)->postJson(route('meetings.uploads.store'), $this->payload(['files' => $tooMany]))->assertStatus(422);
    }

    public function test_total_size_over_500mb_is_rejected(): void
    {
        $files = [
            ['name' => 'a.wav', 'size' => 300_000_000, 'recorded_at' => '2026-10-01T01:00:00Z'],
            ['name' => 'b.wav', 'size' => 300_000_000, 'recorded_at' => '2026-10-01T02:00:00Z'],
        ];
        $this->actingAs(User::factory()->create())->postJson(route('meetings.uploads.store'), $this->payload(['files' => $files]))
            ->assertStatus(422)->assertJsonPath('code', 'too_large');
    }

    public function test_second_inflight_upload_is_blocked_but_a_recording_is_independent(): void
    {
        $u = User::factory()->create();
        $this->actingAs($u)->postJson(route('meetings.uploads.store'), $this->payload())->assertCreated();
        $this->actingAs($u)->postJson(route('meetings.uploads.store'), $this->payload())->assertStatus(409)->assertJsonPath('code', 'active_exists');
        // a live recording is still allowed, and the recorder's orphan check ignores uploads
        $this->actingAs($u)->postJson(route('meetings.store'), ['title' => 'Live', 'consent' => true])->assertCreated();
        $this->actingAs($u)->getJson(route('meetings.active'))->assertJsonPath('meeting.title', 'Live');
    }

    public function test_upload_parts_then_finish_dispatches_finalisation(): void
    {
        Storage::fake('s3');
        Queue::fake();
        $u = User::factory()->create();
        $id = $this->actingAs($u)->postJson(route('meetings.uploads.store'), $this->payload())->json('id');

        $this->actingAs($u)->postJson(route('meetings.upload-parts.store', $id), $this->part(0, 0, 'aaa'))->assertOk();
        $this->actingAs($u)->postJson(route('meetings.upload-parts.store', $id), $this->part(0, 1, 'bbb'))->assertOk();
        $this->actingAs($u)->postJson(route('meetings.upload-parts.store', $id), $this->part(1, 2, 'ccc'))->assertOk();
        $this->actingAs($u)->postJson(route('meetings.finish', $id), ['expected_chunks' => 3])->assertOk()->assertJsonPath('status', 'processing');

        $m = Meeting::find($id);
        $this->assertSame([0, 0, 1], $m->chunks()->orderBy('seq')->pluck('file_index')->all());
        Storage::disk('s3')->assertExists("meetings/{$id}/parts/000002.bin");
        Queue::assertPushed(FinalizeMeetingJob::class);
    }

    public function test_part_validation_and_ownership(): void
    {
        Storage::fake('s3');
        $u = User::factory()->create();
        $id = $this->actingAs($u)->postJson(route('meetings.uploads.store'), $this->payload())->json('id');

        $this->actingAs($u)->postJson(route('meetings.upload-parts.store', $id), $this->part(5, 0))->assertStatus(422)->assertJsonPath('code', 'invalid_part');
        $this->actingAs($u)->postJson(route('meetings.upload-parts.store', $id), ['file_index' => 0, 'seq' => 0, 'audio_base64' => '!!!'])->assertStatus(422)->assertJsonPath('code', 'invalid_audio');
        $big = $this->part(0, 0, str_repeat('a', 4 * 1024 * 1024 + 1));
        $this->actingAs($u)->postJson(route('meetings.upload-parts.store', $id), $big)->assertStatus(422);
        $this->actingAs(User::factory()->create())->postJson(route('meetings.upload-parts.store', $id), $this->part(0, 0))->assertForbidden();
    }

    public function test_recording_chunks_cannot_be_posted_to_the_upload_endpoint(): void
    {
        Storage::fake('s3');
        $u = User::factory()->create();
        $rec = $this->actingAs($u)->postJson(route('meetings.store'), ['title' => 'Live', 'consent' => true])->json('id');
        $this->actingAs($u)->postJson(route('meetings.upload-parts.store', $rec), $this->part(0, 0))->assertStatus(409);
    }

    public function test_incomplete_upload_is_failed_not_stitched(): void
    {
        Storage::fake('s3');
        Queue::fake();
        $u = User::factory()->create();
        $id = $this->actingAs($u)->postJson(route('meetings.uploads.store'), $this->payload())->json('id');
        // file 1 never arrives
        $this->actingAs($u)->postJson(route('meetings.upload-parts.store', $id), $this->part(0, 0))->assertOk();
        $this->actingAs($u)->postJson(route('meetings.finish', $id), ['expected_chunks' => 2])->assertOk();

        $m = Meeting::find($id);
        $this->assertSame('failed', $m->status);
        $this->assertStringContainsString('incomplete', $m->error_message);
        Queue::assertNotPushed(FinalizeMeetingJob::class);
    }

    public function test_sweep_fails_an_upload_cut_off_inside_a_file(): void
    {
        Storage::fake('s3');
        Queue::fake();
        $u = User::factory()->create();
        $id = $this->actingAs($u)->postJson(route('meetings.uploads.store'), $this->payload(['files' => [
            ['name' => 'a.mp3', 'size' => 6, 'recorded_at' => '2026-10-01T01:00:00Z'],
        ]]))->json('id');
        // only half of the file arrived, then the tab was closed: the stale sweep finishes with no client count
        $this->actingAs($u)->postJson(route('meetings.upload-parts.store', $id), $this->part(0, 0, 'aaa'))->assertOk();

        app(\App\Services\Meetings\MeetingRecordingService::class)->finish(Meeting::find($id), null, 'interrupted');

        $m = Meeting::find($id);
        $this->assertSame('failed', $m->status);
        $this->assertStringContainsString('incomplete', $m->error_message);
        Queue::assertNotPushed(FinalizeMeetingJob::class);
    }

    public function test_retry_is_refused_for_an_incomplete_upload(): void
    {
        Storage::fake('s3');
        Queue::fake();
        $u = User::factory()->create();
        $id = $this->actingAs($u)->postJson(route('meetings.uploads.store'), $this->payload())->json('id');
        $this->actingAs($u)->postJson(route('meetings.upload-parts.store', $id), $this->part(0, 0, 'aaa'))->assertOk();
        $this->actingAs($u)->postJson(route('meetings.finish', $id), ['expected_chunks' => 1])->assertOk();
        $this->assertSame('failed', Meeting::find($id)->status);

        $this->actingAs($u)->post(route('meetings.retry', $id))->assertStatus(409);

        $this->assertSame('failed', Meeting::find($id)->status);
        Queue::assertNotPushed(FinalizeMeetingJob::class);
    }
}
