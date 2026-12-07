<?php

namespace Tests\Feature\HR;

use App\Mail\LeaveAttendanceConflictMail;
use App\Models\Division;
use App\Models\HR\DtrRecord;
use App\Models\HR\LeaveApplication;
use App\Models\HR\LeaveAttendanceConflict;
use App\Models\HR\LeaveCredit;
use App\Models\HR\LeaveType;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\HR\LeaveAttendanceConflictService;
use App\Services\HR\LeaveCreditService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Approved leave days with DTR punches are flagged for HR; HR either drops the dates (credits return)
 * or says the leave stands. 2026-10-05, -07 and -09 are Mon, Wed and Fri; 2026-10-10 is a Saturday.
 */
class LeaveAttendanceConflictTest extends TestCase
{
    use RefreshDatabase;

    private const D1 = '2026-10-05';
    private const D2 = '2026-10-07';
    private const D3 = '2026-10-09';
    private const SAT = '2026-10-10';

    private LeaveType $wl;
    private User $chief;
    private User $employee;
    private LeaveAttendanceConflictService $service;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-07 08:00:00');
        $this->service = app(LeaveAttendanceConflictService::class);

        $this->wl = LeaveType::create([
            'code' => 'WL', 'name' => 'Wellness Leave', 'days_per_year' => 5, 'is_creditable' => true,
            'is_deductible' => true, 'auto_grant_annual' => true, 'requires_approval' => true, 'with_pay' => true,
            'applicable_employment_types' => ['permanent'], 'is_active' => true,
        ]);

        $this->chief = User::factory()->create(['email' => 'chief@example.test']);
        $division = Division::create([
            'division_name' => 'Test Division', 'acronym' => 'TD', 'division_chief_id' => $this->chief->id, 'status' => 'active',
        ]);
        $this->chief->update(['division_id' => $division->id]);
        $this->employee = User::factory()->create([
            'division_id' => $division->id, 'emp_category' => 'Plantilla Non-Teaching', 'email' => 'emp@example.test',
        ]);
    }

    private function hr(): User
    {
        $role = Role::create(['name' => 'HR Conflict Test ' . uniqid()]);
        $role->permissions()->attach(Permission::firstOrCreate(['name' => 'hr.leave.cancel.force'], ['module' => 'HR', 'description' => 'x']));
        $user = User::factory()->create();
        $user->roles()->attach($role);

        return $user;
    }

    private function leave(array $dates, array $over = []): LeaveApplication
    {
        $leave = LeaveApplication::create($over + [
            'user_id' => $this->employee->id, 'leave_type_id' => $this->wl->id,
            'date_from' => $dates[0], 'date_to' => end($dates), 'dates' => $dates,
            'days_applied' => \App\Services\HR\LeavePartialCancellationService::daysFor($dates), 'status' => 'approved',
        ]);
        app(LeaveCreditService::class)->applyLeaveDeduction($leave->id);

        return $leave->fresh();
    }

    private function dtr(LeaveApplication $leave, string $date, array $times = [], array $over = []): DtrRecord
    {
        return DtrRecord::create($over + $times + [
            'user_id' => $leave->user_id, 'work_date' => $date, 'attendance_status' => 'on_leave', 'leave_application_id' => $leave->id,
        ]);
    }

    private function used(): float
    {
        return (float) LeaveCredit::where('user_id', $this->employee->id)->where('leave_type_id', $this->wl->id)->where('year', 2026)->value('used');
    }

    // ── Detection ───────────────────────────────────────────────────────────

    public function test_a_leave_day_with_punches_is_flagged_and_a_clean_one_is_not(): void
    {
        $leave = $this->leave([self::D1, self::D2]);
        $this->dtr($leave, self::D1, ['time_in_am' => '07:58:00', 'time_out_pm' => '17:02:00']);
        $this->dtr($leave, self::D2);   // no punches: a normal leave day

        $this->assertSame(['opened' => 1, 'cleared' => 0], $this->service->scan());

        $c = LeaveAttendanceConflict::firstOrFail();
        $this->assertSame(self::D1, $c->work_date->toDateString());
        $this->assertSame('open', $c->status);
        $this->assertSame(['time_in_am' => '07:58:00', 'time_out_pm' => '17:02:00'], $c->punches);
    }

    public function test_scanning_twice_does_not_duplicate_or_reopen_a_dismissed_day(): void
    {
        $leave = $this->leave([self::D1]);
        $this->dtr($leave, self::D1, ['time_in_am' => '08:00:00']);

        $this->service->scan();
        $this->assertSame(['opened' => 0, 'cleared' => 0], $this->service->scan());

        $this->service->dismiss(LeaveAttendanceConflict::pluck('id')->all(), $this->hr(), 'Came in for a meeting only');
        $this->service->scan();

        $this->assertSame(1, LeaveAttendanceConflict::count());
        $this->assertSame('dismissed', LeaveAttendanceConflict::first()->status);
        $this->assertSame(1.0, $this->used());   // the leave stands
    }

    public function test_weekends_pending_leaves_and_future_days_are_not_flagged(): void
    {
        $weekend = $this->leave([self::D1, self::SAT]);
        $this->dtr($weekend, self::SAT, ['time_in_am' => '08:00:00']);

        $pending = LeaveApplication::create([
            'user_id' => $this->employee->id, 'leave_type_id' => $this->wl->id, 'date_from' => self::D3, 'date_to' => self::D3,
            'dates' => [self::D3], 'days_applied' => 1, 'status' => 'pending',
        ]);
        $this->dtr($pending, self::D3, ['time_in_am' => '08:00:00']);

        $future = $this->leave(['2026-12-21']);
        $this->dtr($future, '2026-12-21', ['time_in_am' => '08:00:00']);

        $this->assertSame(['opened' => 0, 'cleared' => 0], $this->service->scan());
    }

    public function test_half_day_leave_is_flagged_only_when_both_halves_were_worked(): void
    {
        $half = $this->leave([self::D1], ['days_applied' => 0.5]);
        $record = $this->dtr($half, self::D1, ['time_in_am' => '08:00:00', 'time_out_am' => '12:00:00']);

        $this->assertSame(['opened' => 0, 'cleared' => 0], $this->service->scan());   // one half worked, as expected

        $record->update(['time_in_pm' => '13:00:00', 'time_out_pm' => '17:00:00']);
        $this->assertSame(['opened' => 1, 'cleared' => 0], $this->service->scan());   // the whole day worked
    }

    public function test_a_conflict_clears_itself_when_the_leave_is_cancelled_another_way(): void
    {
        $leave = $this->leave([self::D1]);
        $this->dtr($leave, self::D1, ['time_in_am' => '08:00:00']);
        $this->service->scan();

        $leave->update(['status' => 'cancelled']);

        $this->assertSame(['opened' => 0, 'cleared' => 1], $this->service->scan());
        $this->assertSame('cleared', LeaveAttendanceConflict::first()->status);
    }

    // ── HR action: cancel ───────────────────────────────────────────────────

    public function test_cancelling_one_day_of_three_returns_that_credit_and_keeps_the_rest(): void
    {
        $leave = $this->leave([self::D1, self::D2, self::D3]);
        foreach ([self::D1, self::D2, self::D3] as $d) {
            $this->dtr($leave, $d, $d === self::D2 ? ['time_in_am' => '08:00:00', 'time_out_pm' => '17:00:00'] : []);
        }
        // The punches come from the biometric device, so regenerating the day (after the leave is dropped) finds them again.
        foreach (['07:58:00', '17:02:00'] as $t) {
            \App\Models\HR\BiometricLog::create([
                'device_employee_id' => 'E1', 'user_id' => $this->employee->id, 'log_datetime' => self::D2 . ' ' . $t,
                'log_type' => 'auto', 'source' => 'biometric', 'is_resolved' => true,
            ]);
        }
        $this->assertSame(3.0, $this->used());
        $this->service->scan();

        $hr = $this->hr();
        $result = $this->service->cancelDates(LeaveAttendanceConflict::pluck('id')->all(), $hr, 'Reported for work');

        $this->assertSame(1, $result['cancelled']);
        $this->assertSame(1.0, $result['restored_days']);
        $this->assertSame([], $result['skipped']);
        $this->assertSame(2.0, $this->used());

        $leave->refresh();
        $this->assertSame('approved', $leave->status);
        $this->assertSame([self::D1, self::D3], $leave->leaveDates());
        $this->assertNull(DtrRecord::where('work_date', self::D2)->value('leave_application_id'));
        $this->assertSame('present', DtrRecord::where('work_date', self::D2)->value('attendance_status'));

        $c = LeaveAttendanceConflict::firstOrFail();
        $this->assertSame('cancelled', $c->status);
        $this->assertSame($hr->id, $c->resolved_by);
    }

    public function test_cancelling_every_remaining_day_cancels_the_whole_leave(): void
    {
        $leave = $this->leave([self::D1, self::D2]);
        foreach ([self::D1, self::D2] as $d) {
            $this->dtr($leave, $d, ['time_in_am' => '08:00:00']);
        }
        $this->service->scan();

        $result = $this->service->cancelDates(LeaveAttendanceConflict::pluck('id')->all(), $this->hr(), null);

        $this->assertSame(2, $result['cancelled']);
        $this->assertSame(2.0, $result['restored_days']);
        $this->assertSame('cancelled', $leave->fresh()->status);
        $this->assertSame(0.0, $this->used());
    }

    public function test_a_locked_dtr_day_must_be_unlocked_first(): void
    {
        $leave = $this->leave([self::D1, self::D2]);
        $this->dtr($leave, self::D1, ['time_in_am' => '08:00:00'], ['is_locked' => true]);
        $this->service->scan();

        $result = $this->service->cancelDates(LeaveAttendanceConflict::pluck('id')->all(), $this->hr(), null);

        $this->assertSame(0, $result['cancelled']);
        $this->assertStringContainsString('locked', $result['skipped'][0]);
        $this->assertSame(2.0, $this->used());
        $this->assertSame('open', LeaveAttendanceConflict::first()->status);
    }

    public function test_a_leave_that_cannot_be_trimmed_is_skipped_with_a_reason(): void
    {
        $leave = $this->leave([self::D1, self::D2], ['source' => 'legacy']);
        $this->dtr($leave, self::D1, ['time_in_am' => '08:00:00']);
        $leave->update(['dates' => null]);   // legacy rows carry no per-date data
        $this->service->scan();

        $result = $this->service->cancelDates(LeaveAttendanceConflict::pluck('id')->all(), $this->hr(), null);

        $this->assertSame(0, $result['cancelled']);
        $this->assertCount(1, $result['skipped']);
        $this->assertSame('approved', $leave->fresh()->status);
    }

    // ── Notices ─────────────────────────────────────────────────────────────

    public function test_new_conflicts_are_emailed_once_to_the_employee_and_the_chief(): void
    {
        Mail::fake();
        $leave = $this->leave([self::D1, self::D2]);
        foreach ([self::D1, self::D2] as $d) {
            $this->dtr($leave, $d, ['time_in_am' => '08:00:00']);
        }
        $this->service->scan();

        $this->assertSame(1, $this->service->notifyNew());
        $this->assertSame(0, $this->service->notifyNew());   // already told

        Mail::assertSent(LeaveAttendanceConflictMail::class, 2);
        Mail::assertSent(LeaveAttendanceConflictMail::class, fn ($m) => $m->hasTo('emp@example.test') && $m->kind === 'employee' && count($m->dates) === 2);
        Mail::assertSent(LeaveAttendanceConflictMail::class, fn ($m) => $m->hasTo('chief@example.test') && $m->kind === 'chief');
    }

    public function test_old_conflicts_are_not_announced_on_a_first_run(): void
    {
        Mail::fake();
        $leave = $this->leave([self::D1]);
        $this->dtr($leave, self::D1, ['time_in_am' => '08:00:00']);
        $this->service->scan();
        LeaveAttendanceConflict::query()->update(['detected_at' => now()->subDays(40)]);

        $this->assertSame(0, $this->service->notifyNew());
        Mail::assertNothingSent();
    }

    public function test_the_employee_is_told_when_dates_are_cancelled(): void
    {
        Mail::fake();
        $leave = $this->leave([self::D1, self::D2]);
        $this->dtr($leave, self::D1, ['time_in_am' => '08:00:00']);
        $this->service->scan();

        $this->service->cancelDates(LeaveAttendanceConflict::pluck('id')->all(), $this->hr(), null);

        Mail::assertSent(LeaveAttendanceConflictMail::class, fn ($m) => $m->kind === 'cancelled' && $m->hasTo('emp@example.test'));
    }

    public function test_the_email_renders_in_the_atlas_layout_for_each_audience(): void
    {
        $leave = $this->leave([self::D1]);
        foreach (['employee', 'chief', 'cancelled'] as $kind) {
            $html = (new LeaveAttendanceConflictMail($kind, $leave->load('leaveType'), $this->employee, [self::D1], 'https://example.test/hr/leave/1'))->render();
            $this->assertStringContainsString($leave->control_no, $html);
            $this->assertStringContainsString('October 5, 2026', $html);
        }
    }

    // ── The HR page ─────────────────────────────────────────────────────────

    public function test_only_hr_with_force_cancel_can_open_the_page_and_act(): void
    {
        $leave = $this->leave([self::D1, self::D2]);
        $this->dtr($leave, self::D1, ['time_in_am' => '08:00:00']);
        $this->service->scan();
        $id = LeaveAttendanceConflict::value('id');

        $this->actingAs($this->employee)->get(route('hr.leave.punch-conflicts.index'))->assertForbidden();
        $this->actingAs($this->employee)->post(route('hr.leave.punch-conflicts.cancel'), ['ids' => [$id]])->assertForbidden();

        $this->actingAs($this->hr())->get(route('hr.leave.punch-conflicts.index'))
            ->assertOk()
            ->assertInertia(fn ($p) => $p->component('HR/Leave/PunchConflicts')
                ->has('groups', 1)->where('groups.0.employee', $this->employee->name)->where('groups.0.rows.0.date', self::D1));
    }

    public function test_hr_can_cancel_and_dismiss_from_the_page(): void
    {
        $a = $this->leave([self::D1, self::D2]);
        $this->dtr($a, self::D1, ['time_in_am' => '08:00:00']);
        $this->dtr($a, self::D2, ['time_in_am' => '08:00:00']);
        $this->service->scan();
        $hr = $this->hr();

        $ids = LeaveAttendanceConflict::orderBy('work_date')->pluck('id')->all();

        $this->actingAs($hr)->post(route('hr.leave.punch-conflicts.dismiss'), ['ids' => [$ids[0]], 'remarks' => 'Worked a half day'])
            ->assertSessionHasNoErrors();
        $this->actingAs($hr)->post(route('hr.leave.punch-conflicts.cancel'), ['ids' => [$ids[1]], 'remarks' => 'Full day worked'])
            ->assertSessionHasNoErrors()->assertSessionHas('success');

        $this->assertSame('dismissed', LeaveAttendanceConflict::find($ids[0])->status);
        $this->assertSame('cancelled', LeaveAttendanceConflict::find($ids[1])->status);
        $this->assertSame([self::D1], $a->fresh()->leaveDates());
        $this->assertSame(1.0, $this->used());
    }
}
