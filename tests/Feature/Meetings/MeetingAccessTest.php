<?php

namespace Tests\Feature\Meetings;

use App\Models\Meetings\Meeting;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesMeetingUsers;
use Tests\TestCase;

class MeetingAccessTest extends TestCase
{
    use CreatesMeetingUsers, RefreshDatabase;

    private function meeting(User $organizer, array $participants = []): Meeting
    {
        $m = Meeting::create(['organizer_id' => $organizer->id, 'title' => 'T', 'status' => 'ready', 'started_at' => now()]);
        foreach ($participants as $p) {
            $m->participants()->create(['user_id' => $p->id]);
        }

        return $m;
    }

    public function test_only_users_with_the_record_permission_can_record(): void
    {
        $plain = User::factory()->create();
        $recorder = $this->recorder();

        $this->assertFalse($plain->can('record', Meeting::class));
        $this->assertTrue($recorder->can('record', Meeting::class));
    }

    public function test_administrator_can_record_and_students_cannot(): void
    {
        $admin = User::factory()->create();
        $admin->roles()->attach(Role::firstOrCreate(['name' => 'Administrator'])->id);
        $student = User::factory()->create();
        $student->roles()->attach(Role::firstOrCreate(['name' => 'Student'])->id);

        $this->assertTrue($admin->can('record', Meeting::class));
        $this->assertFalse($student->can('record', Meeting::class));
    }

    public function test_a_listed_participant_without_the_permission_can_still_view(): void
    {
        $organizer = $this->recorder();
        $participant = User::factory()->create();
        $m = $this->meeting($organizer, [$participant]);

        $this->assertTrue($participant->can('view', $m));
        $this->assertFalse($participant->can('record', Meeting::class));
    }

    public function test_view_and_manage_matrix(): void
    {
        $organizer = User::factory()->create();
        $participant = User::factory()->create();
        $other = User::factory()->create();
        $admin = User::factory()->create();
        $admin->roles()->attach(Role::firstOrCreate(['name' => 'Administrator'])->id);
        $m = $this->meeting($organizer, [$participant]);

        $this->assertTrue($organizer->can('view', $m));
        $this->assertTrue($organizer->can('manage', $m));
        $this->assertTrue($participant->can('view', $m));
        $this->assertFalse($participant->can('manage', $m));
        $this->assertFalse($other->can('view', $m));
        $this->assertTrue($admin->can('view', $m));
        $this->assertTrue($admin->can('manage', $m));
    }
}
