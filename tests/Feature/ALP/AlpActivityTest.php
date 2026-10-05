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
use Tests\TestCase;

class AlpActivityTest extends TestCase
{
    use RefreshDatabase;

    private function alpUser(): User
    {
        $permission = Permission::firstOrCreate(['name' => 'alp.manage'], ['module' => 'ALP', 'description' => 'alp.manage']);
        $role = Role::create(['name' => 'AlpManagerTester_'.uniqid()]);
        $role->permissions()->attach($permission->id);
        $user = User::factory()->create();
        $user->roles()->attach($role->id);

        return $user;
    }

    private function currentSchoolYear(): SchoolYear
    {
        return SchoolYear::create([
            'name' => '2026-2027', 'start_date' => '2026-07-01', 'end_date' => '2027-06-30',
            'is_current' => true, 'status' => 'active',
        ]);
    }

    private function makeCycle(SchoolYear $sy, string $programName): AlpProgramCycle
    {
        $program = AlpProgram::create(['code' => 'ALP-'.uniqid(), 'name' => $programName, 'status' => 'active']);

        return AlpProgramCycle::create(['alp_program_id' => $program->id, 'school_year_id' => $sy->id, 'status' => 'draft']);
    }

    private function activityPayload(array $overrides = []): array
    {
        // Mirrors exactly what the "New activity plan" form in Show.vue submits:
        // start_time/end_time/budget_amount/resources_needed have no input control
        // and are always sent as '' via Inertia's useForm defaults.
        return array_merge([
            'title' => 'Reading Camp',
            'activity_type' => 'regular',
            'start_date' => '2026-09-25',
            'start_time' => '',
            'end_date' => '2026-09-25',
            'end_time' => '',
            'learning_outcomes' => 'Improve reading comprehension.',
            'target_participants' => 'All active ALP members',
            'venue' => 'Gymnasium',
            'is_off_campus' => false,
            'budget_amount' => '',
            'resources_needed' => '',
            'risk_level' => 'low',
            'risk_data' => ['hazards' => [], 'controls' => [], 'emergency_plan' => 'Follow evacuation plan', 'responsible_person' => 'Adviser'],
            'consent_required' => true,
        ], $overrides);
    }

    public function test_store_activity_with_blank_optional_fields_succeeds_instead_of_500(): void
    {
        $user = $this->alpUser();
        $sy = $this->currentSchoolYear();
        $cycle = $this->makeCycle($sy, 'Reading Recovery Program');

        $response = $this->actingAs($user)->post(route('alp.activities.store', $cycle), $this->activityPayload());

        $response->assertRedirect();
        $response->assertSessionHas('success');

        $activity = AlpActivity::where('alp_program_cycle_id', $cycle->id)->first();
        $this->assertNotNull($activity);
        $this->assertNull($activity->start_time);
        $this->assertNull($activity->end_time);
        $this->assertNull($activity->resources_needed);
        $this->assertSame('0.00', $activity->budget_amount);
    }

    public function test_store_activity_still_persists_provided_optional_values(): void
    {
        $user = $this->alpUser();
        $sy = $this->currentSchoolYear();
        $cycle = $this->makeCycle($sy, 'Reading Recovery Program');

        $response = $this->actingAs($user)->post(route('alp.activities.store', $cycle), $this->activityPayload([
            'start_time' => '08:00', 'end_time' => '10:00', 'budget_amount' => '1500.50', 'resources_needed' => 'Projector, handouts',
        ]));

        $response->assertRedirect();

        $activity = AlpActivity::where('alp_program_cycle_id', $cycle->id)->first();
        $this->assertSame('08:00:00', $activity->start_time);
        $this->assertSame('10:00:00', $activity->end_time);
        $this->assertSame('Projector, handouts', $activity->resources_needed);
        $this->assertSame('1500.50', $activity->budget_amount);
    }

    public function test_store_activity_rejects_end_before_start_with_field_error(): void
    {
        $user = $this->alpUser();
        $cycle = $this->makeCycle($this->currentSchoolYear(), 'Reading Recovery Program');

        $response = $this->actingAs($user)->post(route('alp.activities.store', $cycle), $this->activityPayload([
            'start_date' => '2026-09-25', 'end_date' => '2026-09-24',
        ]));

        $response->assertSessionHasErrors('end_date');
        $this->assertSame(0, AlpActivity::where('alp_program_cycle_id', $cycle->id)->count());
    }
}
