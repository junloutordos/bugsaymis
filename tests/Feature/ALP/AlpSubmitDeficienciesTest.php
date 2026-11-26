<?php

namespace Tests\Feature\ALP;

use App\Models\ALP\AlpProgram;
use App\Models\ALP\AlpProgramCycle;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\ALP\AlpComplianceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AlpSubmitDeficienciesTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_failed_submit_lists_every_missing_item_and_points_to_the_forms_tab(): void
    {
        $sy = SchoolYear::firstOrCreate(['name' => '2026-2027'], ['start_date' => '2026-07-01', 'end_date' => '2027-06-30', 'is_current' => true, 'status' => 'active']);
        $program = AlpProgram::create(['code' => 'ALP-'.uniqid(), 'name' => 'Badminton', 'status' => 'active']);
        $cycle = AlpProgramCycle::create(['alp_program_id' => $program->id, 'school_year_id' => $sy->id, 'status' => 'draft']);
        app(AlpComplianceService::class)->seedDocuments($cycle);
        $permission = Permission::firstOrCreate(['name' => 'alp.manage'], ['module' => 'ALP', 'description' => 'alp.manage']);
        $role = Role::create(['name' => 'AlpSubmitTester_'.uniqid()]);
        $role->permissions()->attach($permission->id);
        $user = User::factory()->create();
        $user->roles()->attach($role->id);

        $response = $this->actingAs($user)->post(route('alp.cycles.transition', $cycle), ['action' => 'submit']);

        $response->assertSessionHasErrors('compliance');
        $message = (string) session('errors')->first('compliance');
        $missing = app(AlpComplianceService::class)->deficiencies($cycle->fresh());
        $this->assertGreaterThan(1, count($missing));
        foreach ($missing as $label) {
            $this->assertStringContainsString($label, $message);
        }
        $this->assertStringContainsString('Forms tab', $message);
        $this->assertSame('draft', $cycle->fresh()->status);
    }
}
