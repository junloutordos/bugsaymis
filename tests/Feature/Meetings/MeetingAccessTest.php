<?php

namespace Tests\Feature\Meetings;

use App\Models\Meetings\Meeting;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MeetingAccessTest extends TestCase
{
    use RefreshDatabase;

    private function meeting(User $organizer, array $participants = []): Meeting
    {
        $m = Meeting::create(['organizer_id' => $organizer->id, 'title' => 'T', 'status' => 'ready', 'started_at' => now()]);
        foreach ($participants as $p) {
            $m->participants()->create(['user_id' => $p->id]);
        }

        return $m;
    }

    public function test_employees_can_record_but_students_and_parents_cannot(): void
    {
        $employee = User::factory()->create();
        $student = User::factory()->create();
        $student->roles()->attach(Role::firstOrCreate(['name' => 'Student'])->id);
        $parent = User::factory()->create();
        $parent->roles()->attach(Role::firstOrCreate(['name' => 'Parent'])->id);

        $this->assertTrue($employee->can('record', Meeting::class));
        $this->assertFalse($student->can('record', Meeting::class));
        $this->assertFalse($parent->can('record', Meeting::class));
    }

    public function test_record_ability_matches_the_employees_scope(): void
    {
        $student = User::factory()->create();
        $student->roles()->attach(Role::firstOrCreate(['name' => 'Student'])->id);
        $employee = User::factory()->create();

        foreach ([$student, $employee] as $u) {
            $this->assertSame(
                User::employees()->whereKey($u->id)->exists(),
                $u->fresh()->can('record', Meeting::class)
            );
        }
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
