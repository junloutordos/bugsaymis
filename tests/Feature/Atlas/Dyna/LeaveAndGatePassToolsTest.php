<?php

namespace Tests\Feature\Atlas\Dyna;

use App\Models\Division;
use App\Models\GatePass;
use App\Models\HR\LeaveApplication;
use App\Models\HR\LeaveCredit;
use App\Models\HR\LeaveType;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Atlas\Dyna\DynaScope;
use App\Services\Atlas\Dyna\Tools\GetGatePassesTool;
use App\Services\Atlas\Dyna\Tools\GetLeaveApplicationsTool;
use App\Services\Atlas\Dyna\Tools\GetLeaveCreditsTool;
use App\Services\Atlas\Dyna\Tools\GetWhoIsOnLeaveTool;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LeaveAndGatePassToolsTest extends TestCase
{
    use RefreshDatabase;

    private Division $cid;
    private Division $other;
    private LeaveType $vl;
    private int $badge = 5000;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cid = Division::create(['division_name' => 'CID', 'status' => 'active']);
        $this->other = Division::create(['division_name' => 'Admin Division', 'status' => 'active']);
        $this->vl = LeaveType::factory()->create(['code' => 'VL', 'name' => 'Vacation Leave', 'is_active' => true]);
        $this->travelTo(now()->setDate(2026, 11, 18)->setTime(9, 0));
    }

    private function person(string $name, ?Division $div = null, string $role = 'Staff', array $perms = []): User
    {
        $u = User::factory()->create(['name' => $name, 'status' => 'active', 'account_type' => 'employee', 'division_id' => $div?->id, 'badge_id' => (string) ++$this->badge]);
        $r = Role::firstOrCreate(['name' => $role]);
        foreach ($perms as $p) {
            $r->permissions()->syncWithoutDetaching([Permission::firstOrCreate(['name' => $p], ['module' => 'HR', 'description' => $p])->id]);
        }
        $u->roles()->syncWithoutDetaching([$r->id]);

        return $u->fresh();
    }

    private function chief(Division $div, string $role = 'DivisionChief'): User
    {
        $c = $this->person('Chief of '.$div->division_name, $div, $role);
        $div->update(['division_chief_id' => $c->id]);

        return $c;
    }

    private function leave(User $u, string $from, string $to, string $status = 'approved'): LeaveApplication
    {
        return LeaveApplication::factory()->create(['user_id' => $u->id, 'leave_type_id' => $this->vl->id, 'date_from' => $from, 'date_to' => $to, 'days_applied' => 2, 'status' => $status]);
    }

    private function gate(User $u, string $status = 'Pending', string $date = '2026-11-18'): GatePass
    {
        return GatePass::create(['controlno' => 'GP-'.uniqid(), 'badgeNumber' => (int) $u->badge_id, 'gatepass_type' => 'Official Business', 'gatepass_timeout' => '08:00', 'gatepass_timein' => '17:00',
            'gatepass_date' => $date, 'destination' => 'DepEd Caraga', 'purpose' => 'Submit report', 'date_time_approved' => '', 'actual_timeout' => '', 'actual_timein' => '', 'time_consumed' => '', 'status' => $status]);
    }

    private function rows(array $out): array
    {
        return collect($out['ui'] ?? [])->firstWhere('type', 'table')['rows'] ?? [];
    }

    public function test_scope_accepts_several_manage_permissions(): void
    {
        $hr = $this->person('HR Person', null, 'HR', ['hr.employee.manage']);
        $this->assertSame('all', app(DynaScope::class)->level($hr, ['hr.leave.approve', 'hr.employee.manage']));
        $this->assertSame('own', app(DynaScope::class)->level($this->person('Plain'), ['hr.leave.approve', 'hr.employee.manage']));
    }

    public function test_leave_applications_follow_the_role_scope(): void
    {
        $mine = $this->person('Ana Reyes', $this->cid);
        $theirs = $this->person('Ben Cruz', $this->other);
        $this->leave($mine, '2026-11-20', '2026-11-21', 'pending');
        $this->leave($theirs, '2026-11-24', '2026-11-25', 'approved');
        $admin = $this->person('Admin', null, 'Administrator');
        $chief = $this->chief($this->cid);

        $this->assertCount(2, $this->rows(app(GetLeaveApplicationsTool::class)->execute($admin, [])));
        $this->assertCount(1, $this->rows(app(GetLeaveApplicationsTool::class)->execute($chief, [])));
        $this->assertStringNotContainsString('Ben Cruz', json_encode(app(GetLeaveApplicationsTool::class)->execute($chief, [])));
        $this->assertCount(1, $this->rows(app(GetLeaveApplicationsTool::class)->execute($mine, [])));
        $this->assertSame(1, app(GetLeaveApplicationsTool::class)->execute($admin, ['status' => 'pending'])['count_by_status']['pending']);
        $this->assertCount(1, $this->rows(app(GetLeaveApplicationsTool::class)->execute($admin, ['employee' => 'Cruz, Ben'])));
    }

    public function test_hr_with_the_leave_approve_permission_sees_everyone_and_filters_by_dates(): void
    {
        $hr = $this->person('HR Person', null, 'HR', ['hr.leave.approve']);
        $a = $this->person('Ana Reyes', $this->cid);
        $this->leave($a, '2026-11-20', '2026-11-21');
        $this->leave($a, '2026-12-20', '2026-12-21');

        $this->assertCount(2, $this->rows(app(GetLeaveApplicationsTool::class)->execute($hr, [])));
        $this->assertCount(1, $this->rows(app(GetLeaveApplicationsTool::class)->execute($hr, ['from' => '2026-12-01', 'to' => '2026-12-31'])));
    }

    public function test_leave_credits_of_a_named_employee_respect_scope(): void
    {
        $ana = $this->person('Ana Reyes', $this->cid);
        $ben = $this->person('Ben Cruz', $this->other);
        foreach ([$ana, $ben] as $u) {
            LeaveCredit::create(['user_id' => $u->id, 'leave_type_id' => $this->vl->id, 'year' => 2026, 'earned' => 15, 'carried_over' => 0, 'used' => 3, 'forfeited' => 0, 'monetized' => 0]);
        }
        $chief = $this->chief($this->cid);
        $admin = $this->person('Admin', null, 'Administrator');

        $out = app(GetLeaveCreditsTool::class)->execute($admin, ['employee' => 'Ben Cruz']);
        $this->assertSame('Ben Cruz', $out['employee']);
        $this->assertEquals(12, $this->rows($out)[0]['balance']);

        $this->assertSame('Ana Reyes', app(GetLeaveCreditsTool::class)->execute($chief, ['employee' => 'Reyes Ana'])['employee']);
        $this->assertArrayHasKey('note', app(GetLeaveCreditsTool::class)->execute($chief, ['employee' => 'Ben Cruz'])); // outside the division
        $this->assertArrayHasKey('note', app(GetLeaveCreditsTool::class)->execute($ana, ['employee' => 'Ben Cruz']));    // staff only see themselves
    }

    public function test_who_is_on_leave_lists_approved_leaves_overlapping_the_day_within_scope(): void
    {
        $ana = $this->person('Ana Reyes', $this->cid);
        $ben = $this->person('Ben Cruz', $this->other);
        $this->leave($ana, '2026-11-17', '2026-11-19');                // covers today (Nov 18)
        $this->leave($ben, '2026-11-18', '2026-11-18');                // covers today
        $this->leave($ana, '2026-11-30', '2026-11-30');                // another day
        $this->leave($ben, '2026-11-18', '2026-11-18', 'pending');     // not approved
        $chief = $this->chief($this->cid);

        $all = app(GetWhoIsOnLeaveTool::class)->execute($this->person('Admin', null, 'Administrator'), []);
        $this->assertSame(2, $all['on_leave']);
        $this->assertSame(1, app(GetWhoIsOnLeaveTool::class)->execute($chief, [])['on_leave']);
        $this->assertSame(1, app(GetWhoIsOnLeaveTool::class)->execute($this->person('Admin2', null, 'Administrator'), ['date' => '2026-11-30'])['on_leave']);
        $this->assertArrayHasKey('error', app(GetWhoIsOnLeaveTool::class)->execute($chief, ['date' => 'tomorrow-ish']));
    }

    public function test_gate_passes_follow_the_pages_rules(): void
    {
        $ana = $this->person('Ana Reyes', $this->cid);
        $ben = $this->person('Ben Cruz', $this->other);
        $chief = $this->chief($this->cid);
        $this->gate($ana, 'Pending');
        $this->gate($ana, 'OCD Approved', '2026-11-10');
        $this->gate($ben, 'Pending');
        $hr = $this->person('HR Person', null, 'HR', ['hr.gatepass.cancel.force']);

        $this->assertCount(3, $this->rows(app(GetGatePassesTool::class)->execute($this->person('Admin', null, 'Administrator'), ['from' => '2026-11-01', 'to' => '2026-11-30'])));
        $this->assertCount(3, $this->rows(app(GetGatePassesTool::class)->execute($hr, ['from' => '2026-11-01', 'to' => '2026-11-30'])));
        $this->assertCount(2, $this->rows(app(GetGatePassesTool::class)->execute($ana, ['from' => '2026-11-01', 'to' => '2026-11-30'])));

        // A Division Chief sees their own passes plus their division's PENDING ones: Ana's pending, not her approved one, never Ben's.
        $forChief = app(GetGatePassesTool::class)->execute($chief, ['from' => '2026-11-01', 'to' => '2026-11-30']);
        $this->assertCount(1, $this->rows($forChief));
        $this->assertStringNotContainsString('Ben Cruz', json_encode($forChief));
    }

    public function test_gate_passes_can_be_filtered_by_status_and_employee(): void
    {
        $ana = $this->person('Ana Reyes', $this->cid);
        $admin = $this->person('Admin', null, 'Administrator');
        $this->gate($ana, 'Pending');
        $this->gate($ana, 'Declined');

        $this->assertCount(1, $this->rows(app(GetGatePassesTool::class)->execute($admin, ['status' => 'Declined'])));
        $this->assertCount(2, $this->rows(app(GetGatePassesTool::class)->execute($admin, ['employee' => 'Reyes Ana'])));
        $this->assertArrayHasKey('error', app(GetGatePassesTool::class)->execute($admin, ['from' => 'not a date']));
    }
}
