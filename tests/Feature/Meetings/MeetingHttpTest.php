<?php

namespace Tests\Feature\Meetings;

use App\Models\Meetings\Meeting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MeetingHttpTest extends TestCase
{
    use RefreshDatabase;

    private function begin(User $u, array $extra = []): int
    {
        return $this->actingAs($u)->postJson(route('meetings.store'), array_merge([
            'title' => 'Faculty Assembly',
            'consent' => true,
        ], $extra))->assertCreated()->json('id');
    }

    public function test_store_requires_consent_and_title(): void
    {
        $u = User::factory()->create();
        $this->actingAs($u)->postJson(route('meetings.store'), ['title' => 'X'])->assertStatus(422);
        $this->actingAs($u)->postJson(route('meetings.store'), ['consent' => true])->assertStatus(422);
    }

    public function test_second_active_recording_returns_409_with_code(): void
    {
        $u = User::factory()->create();
        $this->begin($u);
        $this->actingAs($u)->postJson(route('meetings.store'), ['title' => 'B', 'consent' => true])
            ->assertStatus(409)->assertJsonPath('code', 'active_exists');
    }

    public function test_chunk_upload_and_finish_flow(): void
    {
        Storage::fake('s3');
        Queue::fake();
        $u = User::factory()->create();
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
        $organizer = User::factory()->create();
        $guest = User::factory()->create();
        $id = $this->begin($organizer, ['participant_ids' => [$guest->id]]);

        $this->actingAs($guest)->postJson(route('meetings.chunks.store', $id), [
            'seq' => 0, 'duration_ms' => 1, 'audio_base64' => 'data:audio/webm;base64,'.base64_encode('x'),
        ])->assertForbidden();
    }

    public function test_show_is_visible_to_participants_but_not_to_other_employees(): void
    {
        $organizer = User::factory()->create();
        $guest = User::factory()->create();
        $stranger = User::factory()->create();
        $id = $this->begin($organizer, ['participant_ids' => [$guest->id]]);

        $this->actingAs($guest)->get(route('meetings.show', $id))->assertOk();
        $this->actingAs($stranger)->get(route('meetings.show', $id))->assertForbidden();
    }

    public function test_index_lists_only_visible_meetings(): void
    {
        $organizer = User::factory()->create();
        $stranger = User::factory()->create();
        $this->begin($organizer);

        $this->actingAs($organizer)->get(route('meetings.index'))->assertOk()
            ->assertInertia(fn ($p) => $p->component('Meetings/Index')->has('meetings', 1));
        $this->actingAs($stranger)->get(route('meetings.index'))->assertOk()
            ->assertInertia(fn ($p) => $p->has('meetings', 0));
    }

    public function test_active_returns_the_recording_meeting(): void
    {
        $u = User::factory()->create();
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
}
