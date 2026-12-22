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
 * hr.leave.approve is held by HR, Division Chiefs and Academic Unit Heads. On its own it must not let someone
 * certify as HR Officer or give the Campus Director's final approval.
 */
class LeaveStageAuthorityTest extends TestCase
{
    use RefreshDatabase;
    use \Tests\Support\AssumesSignerPin;

    private User $employee;
    private LeaveType $type;

    protected function setUp(): void
    {
        parent::setUp();
        $division = Division::create(['division_name' => 'Finance and Administrative Division', 'acronym' => 'FAD', 'status' => 'active']);
        $this->employee = User::factory()->create(['division_id' => $division->id]);
        $this->type = LeaveType::create([
            'code' => 'VL', 'name' => 'Vacation Leave', 'is_creditable' => false, 'is_deductible' => false,
            'requires_approval' => true, 'with_pay' => true, 'is_active' => true, 'sort_order' => 1,
        ]);
    }

    private function userWith(array $permissions, ?string $roleName = null): User
    {
        $user = User::factory()->create();
        $role = Role::firstOrCreate(['name' => $roleName ?? 'Stage '.uniqid()]);
        foreach ($permissions as $name) {
            $role->permissions()->syncWithoutDetaching([Permission::firstOrCreate(['name' => $name], ['module' => 'HR', 'description' => $name])->id]);
        }
        $user->roles()->attach($role);

        return $user;
    }

    private function leave(string $status): LeaveApplication
    {
        return LeaveApplication::create([
            'user_id' => $this->employee->id, 'leave_type_id' => $this->type->id, 'dates' => ['2026-12-21'],
            'date_from' => '2026-12-21', 'date_to' => '2026-12-21', 'days_applied' => 1,
            'reason' => 'Family matter', 'status' => $status,
        ])->refresh();
    }

    private function act(User $as, LeaveApplication $leave, string $stage, string $action)
    {
        return $this->actingAs($as)->post(route('hr.leave.approve', $leave), ['stage' => $stage, 'action' => $action, 'remarks' => 'ok']);
    }

    private function approverOnly(): User
    {
        return $this->userWith(['hr.leave.view', 'hr.leave.approve']); // what a Division Chief or AUH holds
    }

    private function hrOfficer(): User
    {
        return $this->userWith(['hr.leave.view', 'hr.leave.approve', 'hr.employee.manage']);
    }

    private function director(): User
    {
        return $this->userWith(['hr.leave.view', 'hr.leave.approve'], 'OCD');
    }

    public function test_the_approve_permission_alone_cannot_certify_as_hr_or_approve_as_director(): void
    {
        $pending = $this->leave('pending');
        $this->act($this->approverOnly(), $pending, 'hr_officer', 'certified')->assertForbidden();
        $this->assertSame('pending', $pending->fresh()->status);

        $forwarded = $this->leave('forwarded');
        $this->act($this->approverOnly(), $forwarded, 'campus_director', 'approved')->assertForbidden();
        $this->act($this->hrOfficer(), $forwarded, 'campus_director', 'approved')->assertForbidden();
        $this->assertSame('forwarded', $forwarded->fresh()->status);
    }

    public function test_hr_certifies_and_the_director_approves(): void
    {
        $pending = $this->leave('pending');
        $this->act($this->hrOfficer(), $pending, 'hr_officer', 'certified')->assertSessionHasNoErrors();
        $this->assertSame('hr_verified', $pending->fresh()->status);

        $forwarded = $this->leave('forwarded');
        $this->act($this->director(), $forwarded, 'campus_director', 'approved')->assertSessionHasNoErrors();
        $this->assertSame('approved', $forwarded->fresh()->status);
    }

    public function test_an_administrator_can_act_at_both(): void
    {
        $admin = $this->userWith([], 'Administrator');
        $pending = $this->leave('pending');
        $this->act($admin, $pending, 'hr_officer', 'certified')->assertSessionHasNoErrors();
        $forwarded = $this->leave('forwarded');
        $this->act($admin, $forwarded, 'campus_director', 'approved')->assertSessionHasNoErrors();
    }

    public function test_the_screens_only_offer_what_will_be_accepted(): void
    {
        $pending = $this->leave('pending');
        $canAct = fn (User $user) => $this->actingAs($user)->get(route('hr.leave.show', $pending))
            ->assertOk()->viewData('page')['props']['canActOnStage'];
        $listed = fn (User $user) => collect((new ApprovalInboxService($user))->getPendingItems())
            ->firstWhere('type', 'leave_applications')['count'] ?? 0;

        $unitHead = $this->approverOnly();
        $this->assertFalse($canAct($unitHead));
        $this->assertSame(0, $listed($unitHead));

        $officer = $this->hrOfficer();
        $this->assertTrue($canAct($officer));
        $this->assertSame(1, $listed($officer));
    }
}
