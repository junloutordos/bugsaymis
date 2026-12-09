<?php

namespace Tests\Feature\ALP;

use App\Models\ALP\AlpProgram;
use App\Models\ALP\AlpProgramCycle;
use App\Models\ALP\AlpReport;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AlpReportApprovalTest extends TestCase
{
    use RefreshDatabase;
    use \Tests\Support\AssumesSignatureImage;

    /** A user whose role grants only the given ALP permissions (the route group needs at least alp.view). */
    private function userWith(array $permissions): User
    {
        $role = Role::create(['name' => 'AlpReportTester_'.uniqid()]);
        foreach ($permissions as $name) {
            $permission = Permission::firstOrCreate(['name' => $name], ['module' => 'ALP', 'description' => $name]);
            $role->permissions()->attach($permission->id);
        }
        $user = User::factory()->create();
        $user->forceFill(['signature_pin' => \Illuminate\Support\Facades\Hash::make('123456')])->save();
        $user->roles()->attach($role->id);

        return $user;
    }

    private function cycleWithReport(?User $coordinator = null, string $status = 'submitted'): array
    {
        $sy = SchoolYear::firstOrCreate(
            ['name' => '2026-2027'],
            ['start_date' => '2026-07-01', 'end_date' => '2027-06-30', 'is_current' => true, 'status' => 'active']
        );
        $program = AlpProgram::create(['code' => 'ALP-'.uniqid(), 'name' => 'Reading Recovery Program', 'status' => 'active']);
        $cycle = AlpProgramCycle::create([
            'alp_program_id' => $program->id, 'school_year_id' => $sy->id, 'status' => 'accredited',
            'coordinator_id' => $coordinator?->id,
        ]);
        $report = AlpReport::create([
            'alp_program_cycle_id' => $cycle->id, 'report_type' => 'adviser_evaluation', 'period' => 'Year-end',
            'data' => ['narrative' => 'Sample'], 'status' => $status,
        ]);

        return [$cycle, $report];
    }

    public function test_cycle_coordinator_without_alp_coordinate_permission_can_approve_a_submitted_report(): void
    {
        $coordinator = $this->userWith(['alp.view']);
        [$cycle, $report] = $this->cycleWithReport($coordinator);

        $this->actingAs($coordinator)
            ->post(route('alp.reports.approve', [$cycle->id, $report->id]), ['pin' => '123456'])
            ->assertRedirect();

        $report->refresh();
        $this->assertSame('approved', $report->status);
        $this->assertSame($coordinator->id, $report->reviewed_by);
        $this->assertNotNull($report->approved_at);
    }

    public function test_user_who_is_not_the_cycle_coordinator_and_lacks_the_permissions_gets_403(): void
    {
        $outsider = $this->userWith(['alp.view']);
        [$cycle, $report] = $this->cycleWithReport($this->userWith(['alp.view']));

        $this->actingAs($outsider)
            ->post(route('alp.reports.approve', [$cycle->id, $report->id]), ['pin' => '123456'])
            ->assertForbidden();

        $this->assertSame('submitted', $report->fresh()->status);
    }

    public function test_coordinator_of_another_cycle_cannot_approve_this_cycles_report(): void
    {
        $otherCoordinator = $this->userWith(['alp.view']);
        $this->cycleWithReport($otherCoordinator);
        [$cycle, $report] = $this->cycleWithReport($this->userWith(['alp.view']));

        $this->actingAs($otherCoordinator)
            ->post(route('alp.reports.approve', [$cycle->id, $report->id]), ['pin' => '123456'])
            ->assertForbidden();

        $this->assertSame('submitted', $report->fresh()->status);
    }

    public function test_user_with_alp_coordinate_permission_can_still_approve(): void
    {
        $approver = $this->userWith(['alp.view', 'alp.coordinate']);
        [$cycle, $report] = $this->cycleWithReport();

        $this->actingAs($approver)
            ->post(route('alp.reports.approve', [$cycle->id, $report->id]), ['pin' => '123456'])
            ->assertRedirect();

        $this->assertSame('approved', $report->fresh()->status);
    }

    public function test_coordinator_cannot_approve_another_cycles_report_by_pairing_it_with_their_own_cycle_url(): void
    {
        $coordinator = $this->userWith(['alp.view']);
        [$ownCycle] = $this->cycleWithReport($coordinator);
        [, $foreignReport] = $this->cycleWithReport($this->userWith(['alp.view']));

        $this->actingAs($coordinator)
            ->post(route('alp.reports.approve', [$ownCycle->id, $foreignReport->id]), ['pin' => '123456'])
            ->assertStatus(422);

        $this->assertSame('submitted', $foreignReport->fresh()->status);
    }

    public function test_a_report_that_is_not_submitted_cannot_be_approved_even_by_the_coordinator(): void
    {
        $coordinator = $this->userWith(['alp.view']);
        [$cycle, $report] = $this->cycleWithReport($coordinator, 'draft');

        $this->actingAs($coordinator)
            ->post(route('alp.reports.approve', [$cycle->id, $report->id]), ['pin' => '123456'])
            ->assertStatus(422);

        $this->assertSame('draft', $report->fresh()->status);
    }
}
