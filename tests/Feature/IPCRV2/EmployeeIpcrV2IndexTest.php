<?php

namespace Tests\Feature\IPCRV2;

use App\Models\EmployeeFunction;
use App\Models\FacultyLoading\AcademicTerm;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\IPCRRatingPeriod;
use App\Models\IPCRV2\IpcrV2Record;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EmployeeIpcrV2IndexTest extends TestCase
{
    use RefreshDatabase;

    private function employee(): User
    {
        $role = Role::create(['name' => 'Faculty']);
        $role->permissions()->attach(Permission::firstOrCreate(['name' => 'ipcr.v2.view'], ['module' => 'IPCR V2', 'description' => 'x'])->id);
        $user = User::factory()->create();
        $user->roles()->attach($role->id);

        return $user;
    }

    private function period(array $extra = []): IPCRRatingPeriod
    {
        return IPCRRatingPeriod::create($extra + [
            'label' => '2nd Semester 2026', 'year' => 2026, 'semester' => 2, 'status' => 'open',
            'start_date' => '2026-07-01', 'end_date' => '2026-12-31', 'is_current' => true,
        ]);
    }

    private function coreFunction(User $user, float $weight, array $extra = []): void
    {
        EmployeeFunction::create($extra + [
            'user_id' => $user->id, 'function_type' => 'core', 'source_type' => 'manual',
            'label' => 'Subject', 'weight_percent' => $weight,
        ]);
    }

    private function props(User $user): array
    {
        $page = $this->actingAs($user)->get(route('employee-ipcr-v2.index'))->assertOk()->viewData('page');

        // As the browser receives it.
        return json_decode(json_encode($page['props']), true);
    }

    public function test_index_sends_progress_data_for_own_records_only(): void
    {
        $employee = $this->employee();
        $period = $this->period();
        $record = IpcrV2Record::create(['user_id' => $employee->id, 'rating_period_id' => $period->id]);
        $record->coreItems()->create(['label' => 'Subject', 'weight_percent' => 100, 'target' => 'T', 'actual_accomplishment' => null]);
        IpcrV2Record::create(['user_id' => User::factory()->create()->id, 'rating_period_id' => $period->id]);

        $props = $this->props($employee);

        $this->assertCount(1, $props['records']);
        $this->assertSame('T', $props['records'][0]['core_items'][0]['target']);
        $this->assertSame([], $props['records'][0]['support_items']);
        $this->assertSame([], $props['records'][0]['status_logs']);
        $this->assertSame(0, $props['records'][0]['pending_requests_count']);
        $this->assertSame('2027-01-15', $props['openPeriods'][0]['hr_deadline']);
        $this->assertSame('2026-12-31', $props['openPeriods'][0]['end_date']);
        $this->assertTrue($props['openPeriods'][0]['is_current']);
        $this->assertArrayHasKey('supervisorName', $props);
        $this->assertArrayNotHasKey($period->id, (array) $props['readiness']);
    }

    public function test_readiness_blocks_when_there_are_no_functions(): void
    {
        $employee = $this->employee();
        $period = $this->period();

        $ready = $this->props($employee)['readiness'][$period->id];

        $this->assertSame(0, $ready['core']);
        $this->assertSame(0, $ready['support']);
        $this->assertStringContainsString('Ask HR or your supervisor to add them', $ready['blocker']);
    }

    public function test_readiness_blocks_core_weights_that_miss_100(): void
    {
        $employee = $this->employee();
        $period = $this->period();
        $this->coreFunction($employee, 80);

        $ready = $this->props($employee)['readiness'][$period->id];

        $this->assertSame(1, $ready['core']);
        $this->assertStringContainsString('Your core function weights add up to 80%, not 100%', $ready['blocker']);
    }

    public function test_readiness_allows_weights_within_tolerance(): void
    {
        $employee = $this->employee();
        $period = $this->period();
        $this->coreFunction($employee, 99.6);

        $this->assertNull($this->props($employee)['readiness'][$period->id]['blocker']);
    }

    public function test_readiness_ignores_functions_from_another_term(): void
    {
        $employee = $this->employee();
        $period = $this->period();
        $sy = SchoolYear::create(['name' => '2025-2026', 'start_date' => '2025-08-01', 'end_date' => '2027-06-30', 'is_current' => true, 'status' => 'active']);
        $inTerm = AcademicTerm::create(['school_year_id' => $sy->id, 'name' => '1st Semester', 'term_type' => '1st_semester', 'start_date' => '2026-08-01', 'end_date' => '2026-12-15', 'is_current' => true]);
        $outOfTerm = AcademicTerm::create(['school_year_id' => $sy->id, 'name' => '2nd Semester', 'term_type' => '2nd_semester', 'start_date' => '2027-01-05', 'end_date' => '2027-05-30', 'is_current' => false]);
        $this->coreFunction($employee, 100, ['academic_term_id' => $inTerm->id]);
        $this->coreFunction($employee, 100, ['academic_term_id' => $outOfTerm->id]);

        $ready = $this->props($employee)['readiness'][$period->id];

        $this->assertSame(1, $ready['core']);
        $this->assertNull($ready['blocker']);
    }
}
