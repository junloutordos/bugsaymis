<?php

namespace Tests\Feature\HR;

use App\Models\HR\LeaveApplication;
use App\Models\HR\LeaveCredit;
use App\Models\HR\LeaveType;
use App\Models\HR\ServiceCreditRecord;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LeaveApplicationPrintTest extends TestCase
{
    use RefreshDatabase;

    private function userWithLeaveViewPermission(array $overrides = []): User
    {
        $user = User::factory()->create($overrides);
        $user->roles()->attach($this->rolePermission('hr.leave.view'));

        return $user;
    }

    private function rolePermission(string $permissionName): Role
    {
        $permission = Permission::firstOrCreate(
            ['name' => $permissionName],
            ['module' => 'HR', 'description' => $permissionName],
        );
        $role = Role::create(['name' => 'Leave Print Test '.uniqid()]);
        $role->permissions()->attach($permission);

        return $role;
    }

    public function test_printed_wellness_leave_balance_is_not_deducted_twice(): void
    {
        $applicant = $this->userWithLeaveViewPermission(['emp_category' => 'Plantilla Non-Teaching']);

        $leaveType = LeaveType::create([
            'code'              => 'WL',
            'name'              => 'Wellness Leave',
            'is_creditable'     => true,
            'is_deductible'     => true,
            'requires_approval' => true,
            'with_pay'          => true,
            'is_active'         => true,
        ]);

        $year = now()->year;

        // Deduction for this 3-day application has already been applied
        // (as it would be by LeaveCreditService::applyLeaveDeduction() at
        // approval time): earned 10, used 3 -> balance 7.
        LeaveCredit::create([
            'user_id'       => $applicant->id,
            'leave_type_id' => $leaveType->id,
            'year'          => $year,
            'earned'        => 10,
            'used'          => 3,
        ]);

        $application = LeaveApplication::create([
            'user_id'       => $applicant->id,
            'leave_type_id' => $leaveType->id,
            'date_from'     => now()->toDateString(),
            'date_to'       => now()->addDays(2)->toDateString(),
            'dates'         => [now()->toDateString()],
            'days_applied'  => 3,
            'days_deducted' => 3,
            'status'        => 'approved',
        ]);

        $response = $this->actingAs($applicant)
            ->get(route('hr.leave.print', $application));

        $response->assertInertia(fn ($page) => $page->where('credits.WL.balance', 7));
    }

    public function test_printed_service_credit_balance_uses_sc_key_for_teaching_staff(): void
    {
        $applicant = $this->userWithLeaveViewPermission(['emp_category' => 'Plantilla Teaching']);

        $leaveType = LeaveType::create([
            'code'              => 'CTO',
            'name'              => 'Compensatory Time Off',
            'is_creditable'     => true,
            'is_deductible'     => true,
            'requires_approval' => true,
            'with_pay'          => true,
            'is_active'         => true,
        ]);

        ServiceCreditRecord::create([
            'user_id'         => $applicant->id,
            'service_date'    => now()->subDays(10)->toDateString(),
            'service_type'    => 'school_activity',
            'hours_rendered'  => 8,
            'days_equivalent' => 5,
            'status'          => 'approved',
        ]);

        $application = LeaveApplication::create([
            'user_id'       => $applicant->id,
            'leave_type_id' => $leaveType->id,
            'date_from'     => now()->toDateString(),
            'date_to'       => now()->addDay()->toDateString(),
            'dates'         => [now()->toDateString()],
            'days_applied'  => 2,
            'days_deducted' => 2,
            'status'        => 'approved',
        ]);

        $response = $this->actingAs($applicant)
            ->get(route('hr.leave.print', $application));

        $response->assertInertia(fn ($page) => $page->where('credits.SC.balance', 5));
    }
}
