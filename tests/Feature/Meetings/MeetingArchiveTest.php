<?php

namespace Tests\Feature\Meetings;

use App\Models\Meetings\Meeting;
use App\Models\Meetings\MeetingAccessLog;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesMeetingUsers;
use Tests\TestCase;

class MeetingArchiveTest extends TestCase
{
    use CreatesMeetingUsers, RefreshDatabase;

    private function meeting(User $u, string $status = 'ready'): Meeting
    {
        $m = Meeting::create(['organizer_id' => $u->id, 'title' => 'T '.$status, 'status' => $status, 'started_at' => now()]);
        $m->participants()->create(['user_id' => $u->id]);

        return $m;
    }

    public function test_organizer_archives_and_restores_without_losing_anything(): void
    {
        $u = $this->recorder();
        $m = $this->meeting($u);

        $this->actingAs($u)->post(route('meetings.archive', $m->id))->assertRedirect();
        $m->refresh();
        $this->assertNotNull($m->archived_at);
        $this->assertSame($u->id, (int) $m->archived_by);
        $this->assertSame('ready', $m->status);
        $this->assertDatabaseHas('meetings', ['id' => $m->id]);              // never hard-deleted
        $this->assertTrue(MeetingAccessLog::where(['meeting_id' => $m->id, 'action' => 'archive'])->exists());

        $this->actingAs($u)->post(route('meetings.restore', $m->id))->assertRedirect();
        $m->refresh();
        $this->assertNull($m->archived_at);
        $this->assertNull($m->archived_by);
        $this->assertTrue(MeetingAccessLog::where(['meeting_id' => $m->id, 'action' => 'restore'])->exists());
    }

    public function test_only_finished_meetings_can_be_archived_and_only_once(): void
    {
        $u = $this->recorder();
        foreach (['recording', 'processing'] as $status) {
            $this->actingAs($u)->post(route('meetings.archive', $this->meeting($u, $status)->id))->assertStatus(409);
        }
        foreach (['failed', 'pending'] as $status) {
            $this->actingAs($u)->post(route('meetings.archive', $this->meeting($u, $status)->id))->assertRedirect();
        }
        $done = $this->meeting($u);
        $this->actingAs($u)->post(route('meetings.archive', $done->id))->assertRedirect();
        $this->actingAs($u)->post(route('meetings.archive', $done->id))->assertStatus(409);
        $this->actingAs($u)->post(route('meetings.restore', $this->meeting($u)->id))->assertStatus(409);   // not archived
    }

    public function test_other_users_cannot_archive_but_an_administrator_can(): void
    {
        $u = $this->recorder();
        $m = $this->meeting($u);
        $this->actingAs($this->recorder())->post(route('meetings.archive', $m->id))->assertForbidden();

        $admin = User::factory()->create();
        $admin->roles()->attach(Role::firstOrCreate(['name' => 'Administrator'])->id);
        $this->actingAs($admin)->post(route('meetings.archive', $m->id))->assertRedirect();
    }

    public function test_the_list_hides_archived_meetings_unless_asked(): void
    {
        $u = $this->recorder();
        $live = $this->meeting($u);
        $old = $this->meeting($u);
        $old->update(['archived_at' => now()]);

        $this->actingAs($u)->get(route('meetings.index'))->assertInertia(fn ($p) => $p->has('meetings', 1)->where('meetings.0.id', $live->id));
        $this->actingAs($u)->get(route('meetings.index', ['archived' => 1]))->assertInertia(fn ($p) => $p->has('meetings', 1)->where('meetings.0.id', $old->id)->whereType('meetings.0.archived_at', 'string'));
    }

    public function test_show_exposes_the_archive_state_and_archived_meetings_stay_readable(): void
    {
        $u = $this->recorder();
        $m = $this->meeting($u);
        $m->update(['archived_at' => now()]);

        $this->actingAs($u)->get(route('meetings.show', $m->id))->assertOk()->assertInertia(fn ($p) => $p->whereType('meeting.archived_at', 'string'));
    }
}
