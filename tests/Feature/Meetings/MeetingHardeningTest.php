<?php

namespace Tests\Feature\Meetings;

use App\Events\Meetings\MeetingStatusChanged;
use App\Jobs\Meetings\FinalizeMeetingJob;
use App\Jobs\Meetings\GenerateMinutesJob;
use App\Jobs\Meetings\TranscribeMeetingJob;
use App\Models\Meetings\Meeting;
use App\Models\Meetings\MeetingMinutes;
use App\Models\User;
use App\Services\Meetings\MeetingRecordingException;
use App\Services\Meetings\MeetingRecordingService;
use App\Services\Meetings\MeetingTranscriptionService;
use App\Services\Meetings\TranscribeClientFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\TestCase;

/**
 * Regression tests for the findings of the final whole-branch review (see the ledger's "FIX PASS" line).
 */
class MeetingHardeningTest extends TestCase
{
    use RefreshDatabase;

    private function svc(): MeetingRecordingService
    {
        return app(MeetingRecordingService::class);
    }

    private function b64(string $bytes = 'webm'): string
    {
        return 'data:audio/webm;base64,'.base64_encode($bytes);
    }

    private function recording(?User $org = null): Meeting
    {
        Storage::fake('s3');
        Queue::fake();

        return $this->svc()->start($org ?? User::factory()->create(), ['title' => 'T']);
    }

    /** A disk whose selected operations fail the way s3 does with 'throw' => false (return false/null, no exception). */
    private function brokenDisk(array $overrides): void
    {
        $real = Storage::disk('s3'); // wrap the EXISTING fake so already-stored objects survive
        $proxy = Mockery::mock($real);
        foreach ($overrides as $method => $return) {
            $proxy->shouldReceive($method)->andReturnUsing(is_callable($return) ? $return : fn () => $return);
        }
        Storage::set('s3', $proxy);
    }

    // ── C1: a long pause / network gap must not close the meeting ────────────────────────────────

    public function test_heartbeat_keeps_a_paused_recording_alive_past_the_stale_window(): void
    {
        $org = User::factory()->create();
        $m = $this->recording($org);
        $this->svc()->storeChunk($m, 0, $this->b64(), 30000);
        $m->update(['last_chunk_at' => now()->subMinutes(30)]); // paused for a long break

        $this->actingAs($org)->postJson(route('meetings.heartbeat', $m->id))->assertOk();
        $this->artisan('meetings:close-stale')->assertSuccessful();

        $this->assertSame('recording', $m->fresh()->status);
    }

    public function test_heartbeat_is_organizer_only_and_refused_once_the_recording_ended(): void
    {
        $org = User::factory()->create();
        $guest = User::factory()->create();
        $m = $this->recording($org);
        $m->participants()->create(['user_id' => $guest->id]);

        $this->actingAs($guest)->postJson(route('meetings.heartbeat', $m->id))->assertForbidden();

        $this->svc()->storeChunk($m, 0, $this->b64(), 1000);
        $this->svc()->finish($m, 1);
        $this->actingAs($org)->postJson(route('meetings.heartbeat', $m->id))->assertStatus(409)->assertJsonPath('code', 'not_recording');
    }

    // ── I2: finish()/Finalize must be atomic ─────────────────────────────────────────────────────

    public function test_two_concurrent_finish_calls_dispatch_processing_only_once(): void
    {
        $m = $this->recording();
        $this->svc()->storeChunk($m, 0, $this->b64(), 30000);
        $staleCopy = Meeting::find($m->id); // e.g. the sweep loaded it before the client's /finish landed

        $this->svc()->finish($m, 1);
        $this->svc()->finish($staleCopy, 1, 'interrupted');

        Queue::assertPushed(FinalizeMeetingJob::class, 1);
        $this->assertSame('user_stop', $m->fresh()->ended_reason);
    }

    public function test_finalize_does_nothing_while_another_finalize_holds_the_lock(): void
    {
        $m = $this->recording();
        $this->svc()->storeChunk($m, 0, $this->b64('AAA'), 30000);
        $this->svc()->finish($m, 1);

        $lock = Cache::lock("meeting-finalize:{$m->id}", 60);
        $this->assertTrue($lock->get());
        try {
            (new FinalizeMeetingJob($m->id))->handle();
        } finally {
            $lock->release();
        }

        $this->assertNull($m->fresh()->audio_s3_key);
        $this->assertSame(1, $m->chunks()->count());
    }

    // ── I1: S3 failures must never lose the only copy ────────────────────────────────────────────

    public function test_a_failed_chunk_write_is_an_error_not_a_saved_chunk(): void
    {
        $m = $this->recording();
        $this->brokenDisk(['put' => false]);

        try {
            $this->svc()->storeChunk($m, 0, $this->b64(), 30000);
            $this->fail('expected storage_failed');
        } catch (MeetingRecordingException $e) {
            $this->assertSame('storage_failed', $e->reason);
        }
        $this->assertSame(0, $m->chunks()->count());
    }

    public function test_storage_failure_returns_a_retryable_status_to_the_client(): void
    {
        $org = User::factory()->create();
        $m = $this->recording($org);
        $this->brokenDisk(['put' => false]);

        $this->actingAs($org)->postJson(route('meetings.chunks.store', $m->id), ['seq' => 0, 'duration_ms' => 1000, 'audio_base64' => $this->b64()])
            ->assertStatus(503)->assertJsonPath('code', 'storage_failed');
    }

    public function test_stitching_aborts_and_keeps_every_chunk_when_a_chunk_cannot_be_read(): void
    {
        $m = $this->recording();
        $this->svc()->storeChunk($m, 0, $this->b64('AAA'), 30000);
        $this->svc()->storeChunk($m, 1, $this->b64('BBB'), 30000);
        $this->svc()->finish($m, 2);
        $secondKey = $this->svc()->chunkKey($m, 1);
        $real = Storage::disk('s3');
        $this->brokenDisk(['get' => fn ($key) => $key === $secondKey ? null : $real->get($key)]);

        try {
            (new FinalizeMeetingJob($m->id))->handle();
            $this->fail('expected the job to throw so it is retried');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('chunk', strtolower($e->getMessage()));
        }

        $this->assertSame(2, $m->chunks()->count());
        $this->assertNull($m->fresh()->audio_s3_key);
    }

    public function test_stitching_aborts_and_keeps_every_chunk_when_the_final_upload_fails(): void
    {
        $m = $this->recording();
        $this->svc()->storeChunk($m, 0, $this->b64('AAA'), 30000);
        $this->svc()->finish($m, 1);
        $audioKey = "meetings/{$m->id}/audio.webm";
        $real = Storage::disk('s3');
        $this->brokenDisk(['put' => fn ($key, $contents = null) => $key === $audioKey ? false : $real->put($key, $contents)]);

        try {
            (new FinalizeMeetingJob($m->id))->handle();
            $this->fail('expected the job to throw so it is retried');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('upload', strtolower($e->getMessage()));
        }

        $this->assertSame(1, $m->chunks()->count());
        $this->assertNull($m->fresh()->audio_s3_key);
    }

    // ── I4: retention gaps ───────────────────────────────────────────────────────────────────────

    public function test_every_failure_path_schedules_the_audio_for_deletion(): void
    {
        // (a) no audio / missing chunk 0, via the service
        $a = $this->recording();
        $this->svc()->finish($a, 0);
        $this->assertTrue($a->fresh()->audio_purge_after->isSameDay(now()->addDays(30)));

        // (b) stitching gave up
        $b = Meeting::create(['organizer_id' => User::factory()->create()->id, 'title' => 'B', 'status' => 'processing', 'started_at' => now()]);
        (new FinalizeMeetingJob($b->id))->failed(new \RuntimeException('x'));
        $this->assertTrue($b->fresh()->audio_purge_after->isSameDay(now()->addDays(30)));

        // (c) Transcribe reported FAILED
        $c = Meeting::create(['organizer_id' => User::factory()->create()->id, 'title' => 'C', 'status' => 'processing',
            'started_at' => now(), 'audio_s3_key' => 'k', 'transcribe_job_name' => 'j']);
        $svc = Mockery::mock(MeetingTranscriptionService::class);
        $svc->shouldReceive('poll')->andReturn(['status' => 'FAILED', 'uri' => null, 'failure' => 'boom']);
        $svc->shouldReceive('delete');
        (new TranscribeMeetingJob($c->id))->handle($svc);
        $this->assertSame('failed', $c->fresh()->status);
        $this->assertTrue($c->fresh()->audio_purge_after->isSameDay(now()->addDays(30)));
    }

    public function test_purge_removes_the_whole_meeting_folder_including_leftover_chunks(): void
    {
        Storage::fake('s3');
        $m = Meeting::create(['organizer_id' => User::factory()->create()->id, 'title' => 'T', 'status' => 'failed',
            'started_at' => now(), 'audio_purge_after' => now()->subDay()->toDateString()]); // failed early: no audio_s3_key
        Storage::disk('s3')->put("meetings/{$m->id}/chunks/000000.webm", 'x');
        $m->chunks()->create(['seq' => 0, 's3_key' => "meetings/{$m->id}/chunks/000000.webm", 'bytes' => 1, 'duration_ms' => 1]);

        $this->artisan('meetings:purge-audio')->assertSuccessful();

        Storage::disk('s3')->assertMissing("meetings/{$m->id}/chunks/000000.webm");
        $this->assertSame(0, $m->chunks()->count());
        $this->assertNull($m->fresh()->audio_purge_after);
    }

    public function test_purge_keeps_the_key_when_storage_reports_the_delete_failed(): void
    {
        Storage::fake('s3');
        $bad = Meeting::create(['organizer_id' => User::factory()->create()->id, 'title' => 'bad', 'status' => 'ready', 'started_at' => now(),
            'audio_s3_key' => 'meetings/1/audio.webm', 'audio_purge_after' => now()->subDay()->toDateString()]);
        $this->brokenDisk(['deleteDirectory' => false, 'delete' => false]);

        $this->artisan('meetings:purge-audio')->assertSuccessful();

        $this->assertSame('meetings/1/audio.webm', $bad->fresh()->audio_s3_key);   // retried tomorrow, not orphaned
        $this->assertNotNull($bad->fresh()->audio_purge_after);
    }

    // ── I5: a broadcast outage must not undo finished work ───────────────────────────────────────

    public function test_transcribe_completion_survives_a_broadcast_failure(): void
    {
        Queue::fake();
        Event::listen(MeetingStatusChanged::class, fn () => throw new \RuntimeException('soketi down'));
        $m = Meeting::create(['organizer_id' => User::factory()->create()->id, 'title' => 'T', 'status' => 'processing',
            'stage' => 'transcribing', 'started_at' => now(), 'audio_s3_key' => 'k', 'transcribe_job_name' => 'j']);
        $real = new MeetingTranscriptionService(Mockery::mock(TranscribeClientFactory::class));
        $json = json_decode(file_get_contents(base_path('tests/Fixtures/meetings/transcribe-multi-diarized.json')), true);
        $svc = Mockery::mock(MeetingTranscriptionService::class);
        $svc->shouldReceive('poll')->andReturn(['status' => 'COMPLETED', 'uri' => 'u', 'failure' => null]);
        $svc->shouldReceive('fetchTranscript')->andReturn($json);
        $svc->shouldReceive('parse')->andReturnUsing(fn ($j) => $real->parse($j));
        $svc->shouldReceive('delete');

        (new TranscribeMeetingJob($m->id))->handle($svc); // must not throw

        $m->refresh();
        $this->assertSame(2, $m->segments()->count());
        $this->assertNull($m->transcribe_job_name);           // a retry can never poll the deleted AWS job
        $this->assertSame('minutes', $m->stage);
        Queue::assertPushed(GenerateMinutesJob::class);
    }

    // ── I3: approved minutes are never displaced by a regenerate race ────────────────────────────

    private function processingWithDraft(): array
    {
        $org = User::factory()->create();
        $m = Meeting::create(['organizer_id' => $org->id, 'title' => 'T', 'status' => 'processing', 'stage' => 'minutes', 'started_at' => now()]);
        $m->participants()->create(['user_id' => $org->id]);
        $min = MeetingMinutes::create(['meeting_id' => $m->id, 'revision' => 1, 'status' => 'draft', 'generated_by' => 'ai',
            'content' => ['summary' => 's', 'agenda_items' => [], 'decisions' => [], 'next_meeting' => null]]);

        return [$org, $m, $min];
    }

    public function test_minutes_cannot_be_edited_approved_or_revised_while_a_regenerate_is_running(): void
    {
        [$org, $m] = $this->processingWithDraft();

        $this->actingAs($org)->patchJson(route('meetings.minutes.update', $m->id), ['summary' => 'x'])->assertStatus(409);
        $this->actingAs($org)->postJson(route('meetings.minutes.approve', $m->id))->assertStatus(409);
        $this->actingAs($org)->postJson(route('meetings.minutes.revise', $m->id))->assertStatus(409);
        $this->assertSame('draft', MeetingMinutes::first()->status);
    }
}
