<?php

namespace Tests\Feature\ALP;

use App\Models\ALP\AlpActivity;
use App\Models\ALP\AlpProgram;
use App\Models\ALP\AlpProgramCycle;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AlpCalendarTest extends TestCase
{
    use RefreshDatabase;

    private function alpUser(): User
    {
        $permission = Permission::firstOrCreate(['name' => 'alp.view'], ['module' => 'ALP', 'description' => 'alp.view']);
        $role = Role::create(['name' => 'AlpViewerTester_'.uniqid()]);
        $role->permissions()->attach($permission->id);
        $user = User::factory()->create();
        $user->roles()->attach($role->id);

        return $user;
    }

    private function makeCycle(SchoolYear $sy, string $programName): AlpProgramCycle
    {
        $program = AlpProgram::create(['code' => 'ALP-'.uniqid(), 'name' => $programName, 'status' => 'active']);

        return AlpProgramCycle::create(['alp_program_id' => $program->id, 'school_year_id' => $sy->id, 'status' => 'draft']);
    }

    private function makeActivity(AlpProgramCycle $cycle, array $overrides = []): AlpActivity
    {
        return $cycle->activities()->create(array_merge([
            'title' => 'Reading Camp',
            'activity_type' => 'regular',
            'start_date' => '2026-09-25',
            'end_date' => '2026-09-25',
            'learning_outcomes' => 'Improve reading comprehension.',
            'target_participants' => 'All active members',
            'venue' => 'Gymnasium',
            'risk_level' => 'low',
            'status' => 'approved',
        ], $overrides));
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get(route('alp.calendar.index'))->assertRedirect(route('login'));
    }

    public function test_authorized_user_sees_activities_across_every_club_for_the_school_year(): void
    {
        $user = $this->alpUser();
        $sy = SchoolYear::create([
            'name' => '2026-2027', 'start_date' => '2026-07-01', 'end_date' => '2027-06-30',
            'is_current' => true, 'status' => 'active',
        ]);
        $robotics = $this->makeCycle($sy, 'Robotics Club');
        $debate = $this->makeCycle($sy, 'Debate Club');

        $this->makeActivity($robotics, ['title' => 'Robotics Showcase', 'status' => 'approved']);
        $this->makeActivity($debate, ['title' => 'Debate Tryouts', 'status' => 'draft']);

        $response = $this->actingAs($user)->get(route('alp.calendar.index'));

        $response->assertOk();
        $response->assertInertia(fn (Assert $page) => $page
            ->component('CID/ALP/Calendar')
            ->has('activities', 2)
            ->where('selectedSchoolYearId', $sy->id)
            ->where('activities.0.title', 'Robotics Showcase')
            ->where('activities.0.program_name', 'Robotics Club')
            ->where('activities.1.status', 'draft')
        );
    }

    public function test_activities_outside_the_selected_school_year_are_excluded(): void
    {
        $user = $this->alpUser();
        $currentSy = SchoolYear::create([
            'name' => '2026-2027', 'start_date' => '2026-07-01', 'end_date' => '2027-06-30',
            'is_current' => true, 'status' => 'active',
        ]);
        $priorSy = SchoolYear::create([
            'name' => '2025-2026', 'start_date' => '2025-07-01', 'end_date' => '2026-06-30',
            'is_current' => false, 'status' => 'archived',
        ]);
        $this->makeActivity($this->makeCycle($currentSy, 'Robotics Club'), ['title' => 'This Year']);
        $this->makeActivity($this->makeCycle($priorSy, 'Robotics Club'), ['title' => 'Last Year']);

        $response = $this->actingAs($user)->get(route('alp.calendar.index'));

        $response->assertInertia(fn (Assert $page) => $page
            ->has('activities', 1)
            ->where('activities.0.title', 'This Year')
        );
    }
}
