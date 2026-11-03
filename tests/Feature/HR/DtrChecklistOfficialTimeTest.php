<?php

namespace Tests\Feature\HR;

use App\Models\HR\EmployeeSchedule;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * The printed DTR checklist's "Official Time" block must reflect the
 * employee's latest APPROVED work schedule — not a pending submission
 * awaiting HR review, even if that submission has a later effective_date.
 */
class DtrChecklistOfficialTimeTest extends TestCase
{
    use RefreshDatabase;

    private function viewer(): User
    {
        $permission = Permission::firstOrCreate(
            ['name' => 'hr.dtr.view'],
            ['module' => 'DTR', 'description' => 'View DTR'],
        );
        $role = Role::create(['name' => 'HRDtrViewer_' . uniqid()]);
        $role->permissions()->attach($permission->id);
        $user = User::factory()->create();
        $user->roles()->attach($role->id);

        return $user->fresh();
    }

    private function withOwnPermission(User $user): User
    {
        $permission = Permission::firstOrCreate(
            ['name' => 'dtr.view_own'],
            ['module' => 'DTR', 'description' => 'View own DTR'],
        );
        $role = Role::create(['name' => 'DtrOwnViewer_' . uniqid()]);
        $role->permissions()->attach($permission->id);
        $user->roles()->attach($role->id);

        return $user->fresh();
    }

    public function test_my_checklist_uses_the_approved_schedule_not_a_later_pending_one(): void
    {
        $employee = User::factory()->create(['emp_category' => 'Plantilla Non-Teaching']);
        $this->withOwnPermission($employee);

        EmployeeSchedule::create([
            'user_id'        => $employee->id,
            'name'           => 'Approved Schedule',
            'work_days'      => ['Mon', 'Tue', 'Wed', 'Thu', 'Fri'],
            'time_in'        => '08:00:00',
            'time_out'       => '17:00:00',
            'is_default'     => true,
            'status'         => 'approved',
            'effective_date' => '2026-01-01',
        ]);

        // Pending submission with a later effective_date — must be ignored
        // until HR approves it.
        EmployeeSchedule::create([
            'user_id'        => $employee->id,
            'name'           => 'Pending Submission',
            'work_days'      => ['Mon', 'Tue', 'Wed', 'Thu', 'Fri'],
            'time_in'        => '10:00:00',
            'time_out'       => '19:00:00',
            'is_default'     => false,
            'status'         => 'pending',
            'effective_date' => '2026-07-01',
        ]);

        $this->actingAs($employee)
            ->get(route('hr.my-dtr.checklist', ['month' => '2026-07']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('HR/DTR/PrintChecklist')
                ->where('officialTimes.Mon.time_in', '08:00:00')
                ->where('officialTimes.Mon.time_out', '17:00:00'));
    }

    public function test_admin_print_checklist_uses_the_approved_schedule_not_a_later_pending_one(): void
    {
        $employee = User::factory()->create(['emp_category' => 'Plantilla Non-Teaching']);

        EmployeeSchedule::create([
            'user_id'        => $employee->id,
            'name'           => 'Approved Schedule',
            'work_days'      => ['Mon', 'Tue', 'Wed', 'Thu', 'Fri'],
            'time_in'        => '08:00:00',
            'time_out'       => '17:00:00',
            'is_default'     => true,
            'status'         => 'approved',
            'effective_date' => '2026-01-01',
        ]);

        EmployeeSchedule::create([
            'user_id'        => $employee->id,
            'name'           => 'Pending Submission',
            'work_days'      => ['Mon', 'Tue', 'Wed', 'Thu', 'Fri'],
            'time_in'        => '10:00:00',
            'time_out'       => '19:00:00',
            'is_default'     => false,
            'status'         => 'pending',
            'effective_date' => '2026-07-01',
        ]);

        $this->actingAs($this->viewer())
            ->get(route('hr.dtr.checklist', ['user' => $employee->id, 'month' => '2026-07']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('HR/DTR/PrintChecklist')
                ->where('officialTimes.Mon.time_in', '08:00:00')
                ->where('officialTimes.Mon.time_out', '17:00:00'));
    }

    public function test_checklist_shows_the_approved_custom_lunch_not_a_hardcoded_noon_break(): void
    {
        $employee = User::factory()->create(['emp_category' => 'Plantilla Teaching']);

        EmployeeSchedule::create([
            'user_id'         => $employee->id,
            'name'            => 'Custom Lunch',
            'work_days'       => ['Mon', 'Tue'],
            'daily_schedules' => [
                'Mon' => ['time_in' => '07:30', 'time_out' => '16:30', 'lunch_start' => '11:40', 'lunch_end' => '12:40'],
                'Tue' => ['time_in' => '07:30', 'time_out' => '16:30', 'lunch_start' => '12:30', 'lunch_end' => '13:30'],
            ],
            'is_default'      => true,
            'status'          => 'approved',
            'effective_date'  => '2026-01-01',
        ]);

        $this->actingAs($this->viewer())
            ->get(route('hr.dtr.checklist', ['user' => $employee->id, 'month' => '2026-07']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('officialTimes.Mon.lunch_start', '11:40')
                ->where('officialTimes.Mon.lunch_end', '12:40')
                ->where('officialTimes.Tue.lunch_start', '12:30')
                ->where('officialTimes.Tue.lunch_end', '13:30')
                ->missing('officialTimes.Wed')
                ->where('officialTimeSegments', []));
    }

    public function test_checklist_defaults_to_noon_break_when_lunch_is_missing_or_malformed(): void
    {
        $employee = User::factory()->create(['emp_category' => 'Plantilla Non-Teaching']);

        EmployeeSchedule::create([
            'user_id'         => $employee->id,
            'name'            => 'No / Bad Lunch',
            'work_days'       => ['Mon', 'Tue'],
            'daily_schedules' => [
                'Mon' => ['time_in' => '08:00', 'time_out' => '17:00'],
                // AM/PM typo: lunch end 01:46 is before lunch start.
                'Tue' => ['time_in' => '08:00', 'time_out' => '17:00', 'lunch_start' => '12:00', 'lunch_end' => '01:46'],
            ],
            'is_default'      => true,
            'status'          => 'approved',
            'effective_date'  => '2026-01-01',
        ]);

        $this->actingAs($this->viewer())
            ->get(route('hr.dtr.checklist', ['user' => $employee->id, 'month' => '2026-07']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('officialTimes.Mon.lunch_start', '12:00')
                ->where('officialTimes.Mon.lunch_end', '13:00')
                ->where('officialTimes.Tue.lunch_start', '12:00')
                ->where('officialTimes.Tue.lunch_end', '13:00'));
    }

    public function test_checklist_fallback_uses_the_newest_default_not_the_oldest(): void
    {
        $employee = User::factory()->create(['emp_category' => 'Plantilla Non-Teaching']);

        // Both start after the printed month, so neither is "active"; closed
        // schedules keep is_default = true, so the fallback must pick the newest.
        EmployeeSchedule::create([
            'user_id' => $employee->id, 'name' => 'Old', 'work_days' => ['Mon'],
            'daily_schedules' => ['Mon' => ['time_in' => '07:00', 'time_out' => '16:00']],
            'is_default' => true, 'status' => 'approved',
            'effective_date' => '2098-01-01', 'end_date' => '2098-12-31',
        ]);
        EmployeeSchedule::create([
            'user_id' => $employee->id, 'name' => 'New', 'work_days' => ['Mon'],
            'daily_schedules' => ['Mon' => ['time_in' => '08:00', 'time_out' => '17:00']],
            'is_default' => true, 'status' => 'approved',
            'effective_date' => '2099-01-01',
        ]);

        $this->actingAs($this->viewer())
            ->get(route('hr.dtr.checklist', ['user' => $employee->id, 'month' => '2026-07']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('officialTimes.Mon.time_in', '08:00'));
    }

    public function test_checklist_shows_both_schedules_when_one_takes_effect_mid_period(): void
    {
        $employee = User::factory()->create(['emp_category' => 'Plantilla Non-Teaching']);

        EmployeeSchedule::create([
            'user_id' => $employee->id, 'name' => 'Before', 'work_days' => ['Mon'],
            'daily_schedules' => ['Mon' => ['time_in' => '07:30', 'time_out' => '16:30', 'lunch_start' => '12:00', 'lunch_end' => '13:00']],
            'is_default' => false, 'status' => 'approved',
            'effective_date' => '2026-01-01', 'end_date' => '2026-11-09',
        ]);
        EmployeeSchedule::create([
            'user_id' => $employee->id, 'name' => 'After', 'work_days' => ['Mon'],
            'daily_schedules' => ['Mon' => ['time_in' => '08:00', 'time_out' => '17:00', 'lunch_start' => '12:30', 'lunch_end' => '13:30']],
            'is_default' => true, 'status' => 'approved',
            'effective_date' => '2026-11-10',
        ]);

        $this->actingAs($this->viewer())
            ->get(route('hr.dtr.checklist', ['user' => $employee->id, 'month' => '2026-11']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('officialTimeSegments', 2)
                ->where('officialTimeSegments.0.from', '2026-11-01')
                ->where('officialTimeSegments.0.to', '2026-11-09')
                ->where('officialTimeSegments.0.times.Mon.time_in', '07:30')
                ->where('officialTimeSegments.1.from', '2026-11-10')
                ->where('officialTimeSegments.1.times.Mon.lunch_start', '12:30')
                ->where('officialTimes.Mon.time_in', '08:00'));
    }

    public function test_checklist_falls_back_to_the_default_schedule_when_none_is_active_yet(): void
    {
        $employee = User::factory()->create(['emp_category' => 'Plantilla Non-Teaching']);

        // Default/approved schedule effective in the future relative to the
        // printed month — activeOnDate() won't match, so the is_default
        // fallback should still resolve it.
        EmployeeSchedule::create([
            'user_id'        => $employee->id,
            'name'           => 'Default Schedule',
            'work_days'      => ['Mon', 'Tue', 'Wed', 'Thu', 'Fri'],
            'time_in'        => '08:00:00',
            'time_out'       => '17:00:00',
            'is_default'     => true,
            'status'         => 'approved',
            'effective_date' => '2099-01-01',
        ]);

        $this->actingAs($this->viewer())
            ->get(route('hr.dtr.checklist', ['user' => $employee->id, 'month' => '2026-07']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('officialTimes.Mon.time_in', '08:00:00'));
    }
}
