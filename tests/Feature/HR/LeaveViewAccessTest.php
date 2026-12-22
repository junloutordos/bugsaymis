<?php

namespace Tests\Feature\HR;

use App\Models\AccessDelegation;
use App\Models\Division;
use App\Models\FacultyLoading\AcademicUnit;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\HR\LeaveApplication;
use App\Models\HR\LeaveType;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Who may open one leave application. Faculty and Staff all hold hr.leave.view, so that alone must not be enough. */
class LeaveViewAccessTest extends TestCase
{
    use RefreshDatabase;

    private User $employee;
    private Division $division;
    private LeaveType $type;

    protected function setUp(): void
    {
        parent::setUp();
        $this->division = Division::create(['division_name' => 'Finance and Administrative Division', 'acronym' => 'FAD', 'status' => 'active']);
        $this->employee = $this->userWith(['hr.leave.view', 'hr.leave.file'], ['division_id' => $this->division->id]);
        $this->type = LeaveType::create([
            'code' => 'VL', 'name' => 'Vacation Leave', 'is_creditable' => false, 'is_deductible' => false,
            'requires_approval' => true, 'with_pay' => true, 'is_active' => true, 'sort_order' => 1,
        ]);
    }

    private function userWith(array $permissions, array $attributes = [], ?string $roleName = null): User
    {
        $user = User::factory()->create($attributes);
        $role = Role::create(['name' => $roleName ?? 'Leave View '.uniqid()]);
        foreach ($permissions as $name) {
            $role->permissions()->attach(Permission::firstOrCreate(['name' => $name], ['module' => 'HR', 'description' => $name]));
        }
        $user->roles()->attach($role);

        return $user;
    }

    private function colleague(array $attributes = []): User
    {
        return $this->userWith(['hr.leave.view', 'hr.leave.file'], $attributes);
    }

    private function leave(array $over = []): LeaveApplication
    {
        return LeaveApplication::create(array_merge([
            'user_id' => $this->employee->id, 'leave_type_id' => $this->type->id, 'dates' => ['2026-12-21'],
            'date_from' => '2026-12-21', 'date_to' => '2026-12-21', 'days_applied' => 1,
            'reason' => 'Private medical matter', 'status' => 'pending',
        ], $over))->refresh();
    }

    private function open(User $as, LeaveApplication $leave)
    {
        return $this->actingAs($as)->get(route('hr.leave.show', $leave));
    }

    public function test_a_colleague_cannot_open_someone_elses_leave(): void
    {
        $this->open($this->colleague(), $this->leave())->assertForbidden();
        // Being in the same division is not enough either.
        $this->open($this->colleague(['division_id' => $this->division->id]), $this->leave())->assertForbidden();
    }

    public function test_the_owner_can_and_no_signing_pin_reaches_the_page(): void
    {
        $officer = $this->userWith(['hr.leave.view', 'hr.leave.approve'], ['signature_pin' => '123456']);

        $this->open($this->employee, $this->leave(['hr_officer_id' => $officer->id]))->assertOk()
            ->assertInertia(fn ($page) => $page->has('application.hr_officer.name')
                ->missing('application.hr_officer.signature_pin')
                ->missing('application.user.signature_pin'));
    }

    public function test_hr_and_approvers_can(): void
    {
        $leave = $this->leave();

        foreach (['hr.leave.approve', 'hr.employee.manage', 'hr.leave.cancel.force', 'hr.leave.monitor.view', 'hr.leave.credits.manage', 'hr.leave.credits.reports'] as $permission) {
            $this->open($this->userWith(['hr.leave.view', $permission]), $leave)->assertOk();
        }
        $this->open($this->userWith(['hr.leave.view'], [], 'OCD'), $leave)->assertOk();
    }

    public function test_the_applicants_division_chief_can(): void
    {
        $chief = $this->colleague();
        $this->division->update(['division_chief_id' => $chief->id]);

        $this->open($chief, $this->leave())->assertOk();
    }

    public function test_someone_who_acted_on_it_can(): void
    {
        foreach (['hr_officer_id', 'auh_id', 'division_chief_id', 'approved_by'] as $column) {
            $actor = $this->colleague();
            $this->open($actor, $this->leave([$column => $actor->id]))->assertOk();
        }
    }

    public function test_the_academic_unit_head_who_recommends_it_can(): void
    {
        $head = $this->colleague();
        $year = SchoolYear::create(['name' => '2098-2099', 'start_date' => '2098-06-01', 'end_date' => '2099-03-31', 'is_current' => true, 'status' => 'active']);
        $unit = AcademicUnit::create(['school_year_id' => $year->id, 'code' => 'MATH', 'name' => 'Mathematics Unit', 'unit_type' => 'department', 'head_user_id' => $head->id, 'sort_order' => 1, 'is_active' => true]);
        $this->employee->forceFill(['academic_unit_id' => $unit->id])->save();

        $this->open($head, $this->leave())->assertOk();
    }

    public function test_a_delegate_covering_an_approver_can(): void
    {
        $chief = $this->colleague();
        $this->division->update(['division_chief_id' => $chief->id]);
        $delegate = $this->colleague();
        AccessDelegation::create([
            'delegator_id' => $chief->id, 'delegate_id' => $delegate->id, 'modules' => ['approvals'], 'kind' => 'approvals',
            'so_number' => 'SO-2026-014', 'starts_on' => now()->toDateString(), 'ends_on' => now()->addDays(5)->toDateString(), 'status' => 'active',
        ]);

        $this->open($delegate, $this->leave())->assertOk();
    }

    public function test_covering_someones_approvals_does_not_open_their_own_leave(): void
    {
        $delegate = $this->colleague();
        AccessDelegation::create([
            'delegator_id' => $this->employee->id, 'delegate_id' => $delegate->id, 'modules' => ['approvals'], 'kind' => 'approvals',
            'so_number' => 'SO-2026-015', 'starts_on' => now()->toDateString(), 'ends_on' => now()->addDays(5)->toDateString(), 'status' => 'active',
        ]);

        $this->open($delegate, $this->leave())->assertForbidden();
    }
}
