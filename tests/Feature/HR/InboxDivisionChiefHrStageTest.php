<?php

namespace Tests\Feature\HR;

use App\Models\Division;
use App\Models\HR\LeaveApplication;
use App\Models\HR\LeaveType;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\ApprovalInboxService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * ERR-2026-0198: Division Chiefs hold a seeded hr.leave.approve, so the inbox listed every leave still waiting
 * for HR certification to them with an Approve button that the server could only refuse (409).
 */
class InboxDivisionChiefHrStageTest extends TestCase
{
    use RefreshDatabase;

    private function userWith(array $roles, array $permissions = []): User
    {
        $user = User::factory()->create();
        foreach ($roles as $name) {
            $role = Role::firstOrCreate(['name' => $name]);
            foreach ($permissions as $perm) {
                $role->permissions()->syncWithoutDetaching(
                    Permission::firstOrCreate(['name' => $perm], ['module' => 'HR', 'description' => $perm])->id
                );
            }
            $user->roles()->syncWithoutDetaching([$role->id]);
        }

        return $user;
    }

    private function pendingLeaveInDivision(Division $division): LeaveApplication
    {
        $leaveType = LeaveType::create([
            'code' => 'VL', 'name' => 'Vacation Leave', 'days_per_year' => 15, 'is_creditable' => true, 'is_deductible' => true,
            'requires_approval' => false, 'with_pay' => true, 'applicable_employment_types' => ['permanent'], 'is_active' => true,
        ]);
        $applicant = User::factory()->create(['division_id' => $division->id, 'emp_category' => 'Plantilla Non-Teaching']);

        return LeaveApplication::create([
            'user_id' => $applicant->id, 'leave_type_id' => $leaveType->id,
            'date_from' => now()->addDays(5)->toDateString(), 'date_to' => now()->addDays(5)->toDateString(),
            'dates' => [now()->addDays(5)->toDateString()], 'days_applied' => 1, 'status' => 'pending',
        ]);
    }

    private function leaveIds(User $user): array
    {
        $tab = collect((new ApprovalInboxService($user))->getPendingItems())->firstWhere('type', 'leave_applications');

        return $tab ? array_column($tab['items'], 'id') : [];
    }

    public function test_division_chief_is_not_offered_leave_that_is_still_waiting_for_hr(): void
    {
        $chief = $this->userWith(['DivisionChief'], ['hr.leave.approve']);
        $division = Division::create(['division_name' => 'Test Division', 'acronym' => 'TD', 'division_chief_id' => $chief->id, 'status' => 'active']);
        $this->pendingLeaveInDivision($division);

        $this->assertSame([], $this->leaveIds($chief));
        $this->assertSame(0, (new ApprovalInboxService($chief))->totalPendingCount());
    }

    public function test_hr_officer_still_sees_leave_waiting_for_certification(): void
    {
        $hr = $this->userWith(['HR Officer'], ['hr.leave.approve', 'hr.employees.manage']);
        $division = Division::create(['division_name' => 'Test Division', 'acronym' => 'TD', 'status' => 'active']);
        $leave = $this->pendingLeaveInDivision($division);

        $this->assertSame([$leave->id], $this->leaveIds($hr));
    }

    public function test_division_chief_still_sees_leave_that_hr_has_certified(): void
    {
        $chief = $this->userWith(['DivisionChief'], ['hr.leave.approve']);
        $division = Division::create(['division_name' => 'Test Division', 'acronym' => 'TD', 'division_chief_id' => $chief->id, 'status' => 'active']);
        $leave = $this->pendingLeaveInDivision($division);
        $leave->update(['status' => 'hr_verified']);

        $this->assertSame([$leave->id], $this->leaveIds($chief));
    }

    /** Regression (live on prod 11-12..): the Division Chief scope threw "Undefined variable $escalateChiefRequests", crashing every chief's inbox. */
    public function test_division_chief_scope_for_requests_builds_without_error_in_both_modes(): void
    {
        $chief = $this->userWith(['DivisionChief']);
        $division = Division::create(['division_name' => 'Test Division', 'acronym' => 'TD', 'division_chief_id' => $chief->id, 'status' => 'active']);

        foreach ([true, false] as $escalate) {
            $rows = \App\Support\Rbac\RequestAccess::scopeAwaitingDivisionChief(\App\Models\FacilityRequest::query(), $chief, [$division->id], $escalate)->get();
            $this->assertCount(0, $rows);
        }
    }
}
