<?php

namespace Tests\Feature\Meetings;

use App\Jobs\Meetings\GenerateMinutesJob;
use App\Models\Meetings\Meeting;
use App\Models\Meetings\MeetingMinutes;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class MeetingMinutesHttpTest extends TestCase
{
    use RefreshDatabase;

    private User $organizer;
    private User $guest;
    private Meeting $meeting;

    protected function setUp(): void
    {
        parent::setUp();
        $this->organizer = User::factory()->create(['name' => 'Org Anizer']);
        $this->guest = User::factory()->create(['name' => 'Gus Guest']);
        $this->meeting = Meeting::create(['organizer_id' => $this->organizer->id, 'title' => 'T', 'status' => 'ready',
            'started_at' => now(), 'audio_s3_key' => 'k', 'audio_purge_after' => now()->addDays(30)->toDateString()]);
        $this->meeting->participants()->createMany([['user_id' => $this->organizer->id], ['user_id' => $this->guest->id]]);
    }

    private function draft(): MeetingMinutes
    {
        $m = MeetingMinutes::create(['meeting_id' => $this->meeting->id, 'revision' => 1, 'status' => 'draft', 'generated_by' => 'ai',
            'content' => ['summary' => 's', 'agenda_items' => [], 'decisions' => [], 'next_meeting' => null]]);
        $m->actionItems()->create(['meeting_id' => $this->meeting->id, 'task' => 'Old task']);

        return $m;
    }

    public function test_organizer_can_edit_a_draft_including_action_items(): void
    {
        $m = $this->draft();

        $this->actingAs($this->organizer)->patchJson(route('meetings.minutes.update', $this->meeting->id), [
            'summary' => 'Edited summary',
            'agenda_items' => [['title' => 'Budget', 'discussion' => 'Talked.']],
            'decisions' => [['text' => 'Approve', 'source_ms' => 1000]],
            'next_meeting' => 'Oct 15',
            'action_items' => [['task' => 'New task', 'owner_id' => $this->guest->id, 'owner_name' => null, 'due_date' => '2026-10-10']],
        ])->assertOk();

        $m->refresh();
        $this->assertSame('Edited summary', $m->content['summary']);
        $this->assertSame('user', $m->generated_by);
        $this->assertSame(['New task'], $m->actionItems()->pluck('task')->all());
    }

    public function test_participants_cannot_edit(): void
    {
        $this->draft();
        $this->actingAs($this->guest)->patchJson(route('meetings.minutes.update', $this->meeting->id), ['summary' => 'x'])->assertForbidden();
    }

    public function test_approve_stamps_and_extends_audio_retention_and_locks_edits(): void
    {
        $this->draft();

        $this->actingAs($this->organizer)->postJson(route('meetings.minutes.approve', $this->meeting->id))->assertOk();

        $m = MeetingMinutes::first();
        $this->assertSame('approved', $m->status);
        $this->assertSame($this->organizer->id, $m->approved_by);
        $this->assertTrue($this->meeting->fresh()->audio_purge_after->isSameDay(now()->addDays(90)));

        $this->actingAs($this->organizer)->patchJson(route('meetings.minutes.update', $this->meeting->id), ['summary' => 'sneaky'])->assertStatus(409);
        Queue::fake();
        $this->actingAs($this->organizer)->postJson(route('meetings.minutes.regenerate', $this->meeting->id))->assertStatus(409);
        Queue::assertNothingPushed();
        $this->assertSame('s', $m->fresh()->content['summary']);
    }

    public function test_revise_clones_an_approved_revision_into_a_new_draft(): void
    {
        $m = $this->draft();
        $this->actingAs($this->organizer)->postJson(route('meetings.minutes.approve', $this->meeting->id))->assertOk();

        $this->actingAs($this->organizer)->postJson(route('meetings.minutes.revise', $this->meeting->id))->assertOk();

        $this->assertSame(2, MeetingMinutes::count());
        $new = MeetingMinutes::where('revision', 2)->first();
        $this->assertSame('draft', $new->status);
        $this->assertSame(['Old task'], $new->actionItems()->pluck('task')->all());
        $this->assertSame('approved', $m->fresh()->status); // the approved revision is untouched
    }

    public function test_regenerate_dispatches_and_marks_processing(): void
    {
        Queue::fake();
        $this->meeting->segments()->create(['idx' => 0, 'speaker_label' => 'spk_0', 'start_ms' => 0, 'end_ms' => 1000, 'text' => 'Hello']);
        $this->draft();

        $this->actingAs($this->organizer)->postJson(route('meetings.minutes.regenerate', $this->meeting->id))->assertOk();

        Queue::assertPushed(GenerateMinutesJob::class);
        $this->assertSame('processing', $this->meeting->fresh()->status);
        $this->assertSame('minutes', $this->meeting->fresh()->stage);
    }

    public function test_regenerate_without_a_transcript_is_refused(): void
    {
        Queue::fake();
        $this->actingAs($this->organizer)->postJson(route('meetings.minutes.regenerate', $this->meeting->id))->assertStatus(409);
        Queue::assertNothingPushed();
    }

    public function test_action_item_can_be_ticked_by_its_owner_or_the_organizer_only(): void
    {
        $m = $this->draft();
        $item = $m->actionItems()->first();
        $item->update(['owner_id' => $this->guest->id]);
        $stranger = User::factory()->create();
        $this->meeting->participants()->create(['user_id' => $stranger->id]);

        $this->actingAs($stranger)->patchJson(route('meetings.action-items.toggle', [$this->meeting->id, $item->id]))->assertForbidden();
        $this->actingAs($this->guest)->patchJson(route('meetings.action-items.toggle', [$this->meeting->id, $item->id]))->assertOk();
        $this->assertNotNull($item->fresh()->done_at);
        $this->actingAs($this->organizer)->patchJson(route('meetings.action-items.toggle', [$this->meeting->id, $item->id]))->assertOk();
        $this->assertNull($item->fresh()->done_at);
    }

    public function test_show_exposes_minutes_to_participants(): void
    {
        $this->draft();
        $this->actingAs($this->guest)->get(route('meetings.show', $this->meeting->id))
            ->assertInertia(fn ($p) => $p->where('minutes.revision', 1)->where('minutes.status', 'draft')->has('minutes.action_items', 1));
    }

    public function test_editing_keeps_the_detailed_fields_and_regenerate_passes_the_detail_level(): void
    {
        $this->draft();
        $this->actingAs($this->organizer)->patchJson(route('meetings.minutes.update', $this->meeting->id), [
            'summary' => 's', 'opening' => 'Called to order.', 'adjournment' => 'Adjourned 10 AM.', 'announcements' => ['Flag ceremony'],
            'agenda_items' => [['title' => 'Budget', 'discussion' => "A\n\nB", 'key_points' => ['Point'], 'concerns' => ['Worry'],
                'decision' => 'Approved', 'start_ms' => 1000, 'end_ms' => 9000]],
        ])->assertOk();

        $c = $this->meeting->minutes()->first()->content;
        $this->assertSame('Called to order.', $c['opening']);
        $this->assertSame(['Point'], $c['agenda_items'][0]['key_points']);
        $this->assertSame('Approved', $c['agenda_items'][0]['decision']);
        $this->assertSame(9000, $c['agenda_items'][0]['end_ms']);
        $this->assertSame(['Flag ceremony'], $c['announcements']);

        $this->meeting->segments()->create(['idx' => 0, 'speaker_label' => 'spk_0', 'start_ms' => 0, 'end_ms' => 1000, 'text' => 'x']);
        Queue::fake();
        $this->actingAs($this->organizer)->postJson(route('meetings.minutes.regenerate', $this->meeting->id), ['level' => 'verbatim'])->assertOk();
        Queue::assertPushed(GenerateMinutesJob::class, fn ($j) => $j->level === 'verbatim');
        Meeting::whereKey($this->meeting->id)->update(['status' => 'ready']);
        $this->actingAs($this->organizer)->postJson(route('meetings.minutes.regenerate', $this->meeting->id), ['level' => 'bogus'])->assertStatus(422);
    }

    public function test_redrafting_a_section_needs_manage_access_a_draft_and_a_transcript_range(): void
    {
        $m = $this->draft();
        $m->update(['content' => ['summary' => 's', 'decisions' => [], 'agenda_items' => [['title' => 'Manual', 'discussion' => 'd']]]]);

        $this->actingAs($this->guest)->postJson(route('meetings.minutes.items.regenerate', [$this->meeting->id, 0]))->assertForbidden();
        $this->actingAs($this->organizer)->postJson(route('meetings.minutes.items.regenerate', [$this->meeting->id, 0]))->assertStatus(422); // no start_ms/end_ms
        $m->update(['status' => 'approved']);
        $this->actingAs($this->organizer)->postJson(route('meetings.minutes.items.regenerate', [$this->meeting->id, 0]))->assertStatus(409);
    }
}
