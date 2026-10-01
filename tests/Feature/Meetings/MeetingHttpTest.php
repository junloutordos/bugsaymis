<?php

namespace Tests\Feature\Meetings;

use App\Models\Meetings\Meeting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\CreatesMeetingUsers;
use Tests\TestCase;

class MeetingHttpTest extends TestCase
{
    use CreatesMeetingUsers, RefreshDatabase;

    private function begin(User $u, array $extra = []): int
    {
        return $this->actingAs($u)->postJson(route('meetings.store'), array_merge([
            'title' => 'Faculty Assembly',
            'consent' => true,
        ], $extra))->assertCreated()->json('id');
    }

    public function test_store_requires_consent_and_title(): void
    {
        $u = $this->recorder();
        $this->actingAs($u)->postJson(route('meetings.store'), ['title' => 'X'])->assertStatus(422);
        $this->actingAs($u)->postJson(route('meetings.store'), ['consent' => true])->assertStatus(422);
    }

    public function test_second_active_recording_returns_409_with_code(): void
    {
        $u = $this->recorder();
        $this->begin($u);
        $this->actingAs($u)->postJson(route('meetings.store'), ['title' => 'B', 'consent' => true])
            ->assertStatus(409)->assertJsonPath('code', 'active_exists');
    }

    public function test_chunk_upload_and_finish_flow(): void
    {
        Storage::fake('s3');
        Queue::fake();
        $u = $this->recorder();
        $id = $this->begin($u);
        $audio = 'data:audio/webm;base64,'.base64_encode('abc');

        $this->actingAs($u)->postJson(route('meetings.chunks.store', $id), ['seq' => 0, 'duration_ms' => 30000, 'audio_base64' => $audio])->assertOk();
        $this->actingAs($u)->postJson(route('meetings.chunks.store', $id), ['seq' => 0, 'duration_ms' => 30000, 'audio_base64' => $audio])->assertOk();
        $this->actingAs($u)->postJson(route('meetings.finish', $id), ['expected_chunks' => 1])->assertOk()->assertJsonPath('status', 'processing');
        $this->actingAs($u)->postJson(route('meetings.chunks.store', $id), ['seq' => 1, 'duration_ms' => 1000, 'audio_base64' => $audio])
            ->assertStatus(409)->assertJsonPath('code', 'not_recording');
    }

    public function test_only_the_organizer_can_upload_chunks(): void
    {
        Storage::fake('s3');
        $organizer = $this->recorder();
        $guest = $this->recorder();
        $id = $this->begin($organizer, ['participant_ids' => [$guest->id]]);

        $this->actingAs($guest)->postJson(route('meetings.chunks.store', $id), [
            'seq' => 0, 'duration_ms' => 1, 'audio_base64' => 'data:audio/webm;base64,'.base64_encode('x'),
        ])->assertForbidden();
    }

    public function test_show_is_visible_to_participants_but_not_to_other_employees(): void
    {
        $organizer = $this->recorder();
        $guest = $this->recorder();
        $stranger = $this->recorder();
        $id = $this->begin($organizer, ['participant_ids' => [$guest->id]]);

        $this->actingAs($guest)->get(route('meetings.show', $id))->assertOk();
        $this->actingAs($stranger)->get(route('meetings.show', $id))->assertForbidden();
    }

    public function test_index_lists_only_visible_meetings(): void
    {
        $organizer = $this->recorder();
        $stranger = $this->recorder();
        $this->begin($organizer);

        $this->actingAs($organizer)->get(route('meetings.index'))->assertOk()
            ->assertInertia(fn ($p) => $p->component('Meetings/Index')->has('meetings', 1));
        $this->actingAs($stranger)->get(route('meetings.index'))->assertOk()
            ->assertInertia(fn ($p) => $p->has('meetings', 0));
    }

    public function test_active_returns_the_recording_meeting(): void
    {
        $u = $this->recorder();
        $this->actingAs($u)->getJson(route('meetings.active'))->assertOk()->assertJsonPath('meeting', null);
        $id = $this->begin($u);
        $this->actingAs($u)->getJson(route('meetings.active'))->assertJsonPath('meeting.id', $id);
    }

    public function test_participant_search_returns_only_employees_matching_the_query(): void
    {
        $u = User::factory()->create(['name' => 'Searcher Person']);
        User::factory()->create(['name' => 'Maria Santos']);

        $this->actingAs($u)->getJson(route('meetings.participants.search', ['q' => 'Maria']))
            ->assertOk()->assertJsonCount(1)->assertJsonPath('0.name', 'Maria Santos');
    }

    public function test_retry_restarts_transcription_for_a_failed_meeting_with_audio(): void
    {
        Queue::fake();
        $org = $this->recorder();
        $guest = $this->recorder();
        $m = Meeting::create(['organizer_id' => $org->id, 'title' => 'T', 'status' => 'failed', 'started_at' => now(),
            'audio_s3_key' => 'meetings/1/audio.webm', 'transcribe_job_name' => 'old', 'error_message' => 'x']);
        $m->participants()->create(['user_id' => $guest->id]);

        $this->actingAs($guest)->post(route('meetings.retry', $m->id))->assertForbidden();
        $this->actingAs($org)->post(route('meetings.retry', $m->id))->assertRedirect();

        $m->refresh();
        $this->assertSame('processing', $m->status);
        $this->assertNull($m->transcribe_job_name);
        $this->assertNull($m->error_message);
        Queue::assertPushed(\App\Jobs\Meetings\TranscribeMeetingJob::class);
    }

    public function test_retry_is_refused_unless_the_meeting_failed(): void
    {
        $org = $this->recorder();
        $m = Meeting::create(['organizer_id' => $org->id, 'title' => 'T', 'status' => 'ready', 'started_at' => now(), 'audio_s3_key' => 'k']);

        $this->actingAs($org)->post(route('meetings.retry', $m->id))->assertStatus(409);
    }

    public function test_organizer_can_rename_and_clear_a_speaker_and_labels_are_validated(): void
    {
        $org = $this->recorder();
        $m = Meeting::create(['organizer_id' => $org->id, 'title' => 'T', 'status' => 'ready', 'started_at' => now()]);

        $this->actingAs($org)->patch(route('meetings.speakers.update', $m->id), ['label' => 'spk_1', 'name' => '  Dir. Reyes '])->assertRedirect();
        $this->assertSame(['spk_1' => 'Dir. Reyes'], $m->fresh()->speaker_names);

        $this->actingAs($org)->patch(route('meetings.speakers.update', $m->id), ['label' => 'spk_1', 'name' => ''])->assertRedirect();
        $this->assertNull($m->fresh()->speaker_names);

        $this->actingAs($org)->patchJson(route('meetings.speakers.update', $m->id), ['label' => 'evil', 'name' => 'x'])->assertStatus(422);
    }

    public function test_show_lists_transcript_segments_with_resolved_speaker_names(): void
    {
        $org = $this->recorder();
        $m = Meeting::create(['organizer_id' => $org->id, 'title' => 'T', 'status' => 'ready', 'started_at' => now(), 'speaker_names' => ['spk_0' => 'Dir. Reyes']]);
        $m->segments()->create(['idx' => 0, 'speaker_label' => 'spk_0', 'start_ms' => 0, 'end_ms' => 1000, 'text' => 'Hello']);

        $this->actingAs($org)->get(route('meetings.show', $m->id))->assertInertia(fn ($p) => $p
            ->has('segments', 1)->where('segments.0.speaker', 'Dir. Reyes')->where('segments.0.text', 'Hello'));
    }

    public function test_the_chunk_endpoint_accepts_a_browser_style_data_url_with_codecs(): void
    {
        Storage::fake('s3');
        $u = $this->recorder();
        $id = $this->begin($u);

        $this->actingAs($u)->postJson(route('meetings.chunks.store', $id), [
            'seq' => 0, 'duration_ms' => 30000,
            'audio_base64' => 'data:audio/webm;codecs=opus;base64,'.base64_encode('opus-bytes'),
        ])->assertOk();
    }

    public function test_show_exposes_upload_parts_and_order_warning(): void
    {
        $u = $this->recorder();
        $m = Meeting::create(['organizer_id' => $u->id, 'title' => 'U', 'status' => 'ready', 'started_at' => now(), 'source' => 'upload',
            'upload_files' => [
                ['index' => 0, 'name' => 'a.mp3', 'creation_time' => '2026-10-01T10:00:00+00:00', 'start_ms' => 0, 'duration_ms' => 1000],
                ['index' => 1, 'name' => 'b.mp3', 'creation_time' => '2026-10-01T09:00:00+00:00', 'start_ms' => 1000, 'duration_ms' => 1000],
            ]]);
        $m->participants()->create(['user_id' => $u->id]);

        $this->actingAs($u)->get(route('meetings.show', $m->id))
            ->assertInertia(fn ($page) => $page->where('meeting.source', 'upload')
                ->where('meeting.upload_order_warning', true)
                ->where('meeting.upload_files.1.name', 'b.mp3'));
    }

    public function test_index_tells_the_page_whether_the_user_can_record(): void
    {
        $this->actingAs($this->recorder())->get(route('meetings.index'))
            ->assertInertia(fn ($p) => $p->where('can_record', true));
        $this->actingAs(User::factory()->create())->get(route('meetings.index'))
            ->assertInertia(fn ($p) => $p->where('can_record', false));
        $this->actingAs(User::factory()->create())->postJson(route('meetings.store'), ['title' => 'X', 'consent' => true])->assertForbidden();
    }
}
