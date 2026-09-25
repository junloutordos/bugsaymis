<?php

namespace Tests\Feature\HR;

use App\Models\HR\DtrRecord;
use App\Models\HR\LeaveApplication;
use App\Models\HR\LeaveCredit;
use App\Models\HR\LeaveType;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\HR\DTRService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * A leave filed for Sep 1, Nov 3 and Dec 1 is stored with date_from=Sep 1,
 * date_to=Dec 1. Nothing may treat that as every day in between.
 */
class LeaveNonContiguousDatesTest extends TestCase
{
    use RefreshDatabase;

    private LeaveType $wl;

    protected function setUp(): void
    {
        parent::setUp();

        $this->wl = LeaveType::create([
            'code' => 'WL', 'name' => 'Wellness Leave', 'is_creditable' => true, 'is_deductible' => true,
            'requires_approval' => true, 'with_pay' => true, 'is_active' => true, 'sort_order' => 1,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function scatteredLeave(User $user): LeaveApplication
    {
        return LeaveApplication::create([
            'user_id' => $user->id, 'leave_type_id' => $this->wl->id,
            'date_from' => '2026-09-01', 'date_to' => '2026-12-01',
            'dates' => ['2026-09-01', '2026-11-03', '2026-12-01'],
            'days_applied' => 3, 'status' => 'approved',
        ]);
    }

    public function test_leave_dates_are_the_filed_dates_not_the_range(): void
    {
        $leave = $this->scatteredLeave(User::factory()->create());

        $this->assertSame(['2026-09-01', '2026-11-03', '2026-12-01'], $leave->leaveDates());
        $this->assertTrue($leave->coversDate('2026-11-03'));
        $this->assertFalse($leave->coversDate('2026-09-02'));
    }

    public function test_legacy_row_without_dates_covers_its_whole_range(): void
    {
        $leave = LeaveApplication::create([
            'user_id' => User::factory()->create()->id, 'leave_type_id' => $this->wl->id,
            'date_from' => '2026-09-01', 'date_to' => '2026-09-03',
            'days_applied' => 3, 'status' => 'approved',
        ]);

        $this->assertSame(['2026-09-01', '2026-09-02', '2026-09-03'], $leave->leaveDates());
    }

    public function test_approval_tags_only_the_filed_days_in_the_dtr(): void
    {
        $user = User::factory()->create();
        foreach (['2026-09-01', '2026-09-02', '2026-09-03'] as $d) {
            DtrRecord::create(['user_id' => $user->id, 'work_date' => $d, 'attendance_status' => 'present']);
        }
        $leave = $this->scatteredLeave($user);

        app(DTRService::class)->applyLeaveToExistingDtrRecords($leave);

        $status = DtrRecord::where('user_id', $user->id)->orderBy('work_date')
            ->get()->mapWithKeys(fn ($r) => [$r->work_date->toDateString() => $r->attendance_status])->all();
        $this->assertSame(['2026-09-01' => 'on_leave', '2026-09-02' => 'present', '2026-09-03' => 'present'], $status);
    }

    public function test_hr_dashboard_does_not_list_employee_on_a_gap_day(): void
    {
        $role = Role::create(['name' => 'HR Dash '.uniqid()]);
        foreach (['hr.dashboard.view', 'hr.employees.manage'] as $name) {
            $role->permissions()->attach(Permission::firstOrCreate(['name' => $name], ['module' => 'HR', 'description' => 'x']));
        }
        $viewer = User::factory()->create();
        $viewer->roles()->attach($role->id);
        $this->scatteredLeave(User::factory()->create(['name' => 'Scattered Leaver']));

        Carbon::setTestNow('2026-09-02 09:00:00');
        $this->actingAs($viewer)->get(route('hr.dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('hr.onLeaveToday', 0));

        Carbon::setTestNow('2026-11-03 09:00:00');
        $this->actingAs($viewer)->get(route('hr.dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('hr.onLeaveToday', 1)
                ->where('hr.onLeaveToday.0.name', 'Scattered Leaver'));
    }

    public function test_initialize_page_exposes_current_year_usage(): void
    {
        $role = Role::create(['name' => 'Credit Init '.uniqid()]);
        $role->permissions()->attach(Permission::firstOrCreate(['name' => 'hr.leave.credits.manage'], ['module' => 'HR', 'description' => 'x']));
        $hr = User::factory()->create(['account_type' => 'admin']);
        $hr->roles()->attach($role->id);
        $emp = User::factory()->create(['emp_category' => 'Plantilla Teaching', 'account_type' => 'employee', 'status' => 'active']);
        LeaveCredit::create([
            'user_id' => $emp->id, 'leave_type_id' => $this->wl->id, 'year' => now()->year,
            'earned' => 0, 'carried_over' => 5, 'used' => 1, 'forfeited' => 0, 'monetized' => 0,
        ]);

        $this->actingAs($hr)->get(route('hr.leave-credits.initialize'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('currentYear', now()->year)
                ->where("existingCredits.{$emp->id}.WL.used", 1)
                ->where("existingCredits.{$emp->id}.WL.balance", 4));
    }
}
