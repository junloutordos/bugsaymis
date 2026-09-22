<?php

namespace Tests\Feature\HR;

use App\Models\HR\DtrRecord;
use App\Models\HR\LeaveCredit;
use App\Models\HR\LeaveTardinessDeduction;
use App\Models\HR\LeaveType;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class LeaveTardinessHttpTest extends TestCase
{
    use RefreshDatabase;

    private LeaveType $vl;

    protected function setUp(): void
    {
        parent::setUp();
        config(['leave_tardiness.first_month' => '2026-09']);
        Carbon::setTestNow('2026-10-05 09:00:00');

        $this->vl = LeaveType::create([
            'code' => 'VL', 'name' => 'Vacation Leave', 'is_creditable' => true, 'is_deductible' => true,
            'requires_approval' => true, 'with_pay' => true, 'is_active' => true, 'sort_order' => 1,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function hr(): User
    {
        $perm = Permission::firstOrCreate(['name' => 'hr.leave.credits.manage'], ['module' => 'HR', 'description' => 'manage']);
        $role = Role::create(['name' => 'Tardiness HR '.uniqid()]);
        $role->permissions()->attach($perm);
        $user = User::factory()->create(['account_type' => 'admin']);
        $user->roles()->attach($role->id);

        return $user;
    }

    private function lateEmployee(string $name = 'Late Employee', float $vl = 5): User
    {
        $user = User::factory()->create(['name' => $name, 'emp_category' => 'Plantilla Non-Teaching', 'account_type' => 'employee', 'status' => 'active']);
        LeaveCredit::create(['user_id' => $user->id, 'leave_type_id' => $this->vl->id, 'year' => 2026, 'earned' => $vl]);
        foreach ([['2026-09-01', 100, 0], ['2026-09-02', 90, 15], ['2026-09-03', 0, 40]] as [$date, $late, $ut]) {
            DtrRecord::create(['user_id' => $user->id, 'work_date' => $date, 'late_minutes' => $late, 'undertime_minutes' => $ut, 'is_locked' => true]);
        }

        return $user;
    }

    public function test_only_credit_managers_can_open_the_workbench(): void
    {
        $this->actingAs(User::factory()->create())->get(route('hr.leave-credits.tardiness'))->assertForbidden();
        $this->actingAs(User::factory()->create())->post(route('hr.leave-credits.tardiness.prepare'), ['month' => '2026-09'])->assertForbidden();
    }

    public function test_index_defaults_to_the_last_completed_month_and_lists_only_employees_with_lates(): void
    {
        $this->lateEmployee('Late Employee');
        User::factory()->create(['name' => 'On Time', 'emp_category' => 'Plantilla Non-Teaching', 'account_type' => 'employee', 'status' => 'active']);
        $hr = $this->hr();

        $this->actingAs($hr)->post(route('hr.leave-credits.tardiness.prepare'), ['month' => '2026-09'])->assertSessionHas('success');

        $this->actingAs($hr)->get(route('hr.leave-credits.tardiness'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('HR/Leave/Credits/Tardiness')
                ->where('month', '2026-09')
                ->where('firstMonth', '2026-09')
                ->where('divisor', 22)
                ->has('rows', 1)
                ->where('rows.0.user.name', 'Late Employee')
                ->where('rows.0.status', 'draft')
                ->where('rows.0.day_equivalent', 0.51)
                ->where('rows.0.charged_vl', 0.51)
                ->where('rows.0.vl_balance', 5.0)
                ->where('rows.0.can_post', true)
                ->has('rows.0.lines', 3)
                ->where('kpis.employees', 1)
                ->where('kpis.drafts', 1));
    }

    public function test_preparing_a_month_before_go_live_is_refused(): void
    {
        $this->actingAs($this->hr())->post(route('hr.leave-credits.tardiness.prepare'), ['month' => '2026-08'])
            ->assertSessionHas('error');
        $this->assertSame(0, LeaveTardinessDeduction::count());
    }

    public function test_hr_can_exclude_a_day_and_the_reason_is_required(): void
    {
        $this->lateEmployee();
        $hr = $this->hr();
        $this->actingAs($hr)->post(route('hr.leave-credits.tardiness.prepare'), ['month' => '2026-09']);
        $line = LeaveTardinessDeduction::first()->lines()->where('work_date', '2026-09-03')->first();

        $this->actingAs($hr)->patch(route('hr.leave-credits.tardiness.lines.update', $line), ['is_excluded' => true])
            ->assertSessionHas('error');
        $this->assertFalse($line->fresh()->is_excluded);

        $this->actingAs($hr)->patch(route('hr.leave-credits.tardiness.lines.update', $line), ['is_excluded' => true, 'exclusion_reason' => 'Work suspension'])
            ->assertSessionMissing('error');
        $this->assertTrue($line->fresh()->is_excluded);
        $this->assertSame(205, (int) LeaveTardinessDeduction::first()->chargeable_minutes_vl);
    }

    public function test_posting_needs_the_override_when_there_are_warnings_and_reports_per_employee(): void
    {
        Carbon::setTestNow('2026-09-15 09:00:00');   // month not ended → warning
        $this->lateEmployee('Ana');
        $hr = $this->hr();
        $this->actingAs($hr)->post(route('hr.leave-credits.tardiness.prepare'), ['month' => '2026-09']);
        $id = LeaveTardinessDeduction::first()->id;

        $this->actingAs($hr)->post(route('hr.leave-credits.tardiness.post'), ['ids' => [$id]])
            ->assertSessionHas('error');
        $this->assertSame('draft', LeaveTardinessDeduction::find($id)->status);

        $this->actingAs($hr)->post(route('hr.leave-credits.tardiness.post'), ['ids' => [$id], 'override' => true])
            ->assertSessionHas('success');
        $this->assertSame('posted', LeaveTardinessDeduction::find($id)->status);
    }

    public function test_bulk_post_posts_what_it_can_and_reports_the_rest(): void
    {
        $good = $this->lateEmployee('Good Row');
        $teacher = User::factory()->create(['name' => 'No Salary Teacher', 'emp_category' => 'Plantilla Teaching', 'account_type' => 'employee', 'status' => 'active']);
        DtrRecord::create(['user_id' => $teacher->id, 'work_date' => '2026-09-02', 'late_minutes' => 30, 'undertime_minutes' => 0, 'is_locked' => true]);
        $hr = $this->hr();
        $this->actingAs($hr)->post(route('hr.leave-credits.tardiness.prepare'), ['month' => '2026-09']);
        $ids = LeaveTardinessDeduction::pluck('id')->all();

        $response = $this->actingAs($hr)->post(route('hr.leave-credits.tardiness.post'), ['ids' => $ids]);

        $response->assertSessionHas('success')->assertSessionHas('error');
        $this->assertStringContainsString('No Salary Teacher', session('error'));
        $this->assertSame('posted', LeaveTardinessDeduction::where('user_id', $good->id)->value('status'));
        $this->assertSame('draft', LeaveTardinessDeduction::where('user_id', $teacher->id)->value('status'));
    }

    public function test_manual_salary_then_void_flow(): void
    {
        $teacher = User::factory()->create(['emp_category' => 'Plantilla Teaching', 'account_type' => 'employee', 'status' => 'active']);
        DtrRecord::create(['user_id' => $teacher->id, 'work_date' => '2026-09-02', 'late_minutes' => 60, 'undertime_minutes' => 0, 'is_locked' => true]);
        $hr = $this->hr();
        $this->actingAs($hr)->post(route('hr.leave-credits.tardiness.prepare'), ['month' => '2026-09']);
        $d = LeaveTardinessDeduction::first();

        $this->actingAs($hr)->post(route('hr.leave-credits.tardiness.salary', $d), ['monthly_salary' => 44000])->assertSessionMissing('error');
        $this->assertSame('manual', $d->fresh()->salary_source);

        $this->actingAs($hr)->post(route('hr.leave-credits.tardiness.post'), ['ids' => [$d->id]])->assertSessionHas('success');
        $this->assertSame('posted', $d->fresh()->status);

        $this->actingAs($hr)->post(route('hr.leave-credits.tardiness.void', $d), [])->assertSessionHasErrors('reason');
        $this->actingAs($hr)->post(route('hr.leave-credits.tardiness.void', $d), ['reason' => 'DTR corrected'])->assertSessionMissing('error');

        $this->assertSame('voided', $d->fresh()->status);
        $this->assertSame(2, LeaveTardinessDeduction::where('user_id', $teacher->id)->max('revision'));
    }
}
