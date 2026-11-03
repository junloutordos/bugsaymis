<?php

namespace Tests\Feature\HR;

use App\Jobs\HR\RegenerateDtrForHoliday;
use App\Models\HR\BiometricLog;
use App\Models\HR\DtrRecord;
use App\Models\HR\EmployeeSchedule;
use App\Models\HR\Holiday;
use App\Models\HR\LeaveApplication;
use App\Models\Role;
use App\Models\SchoolCalendarEvent;
use App\Models\User;
use App\Services\HR\DTRService;
use App\Services\HR\HolidayCalendar;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Tests\TestCase;

/**
 * Work suspensions that target one employee category: DTR, prints, leave without pay,
 * the refresh job, and the automatic Academic Calendar entry.
 * Schedule: Mon-Fri 08:00-17:00, lunch 12:00-13:00. 2026-10-14 is a Wednesday.
 */
class WorkSuspensionAudienceTest extends TestCase
{
    use RefreshDatabase;

    private const DAY = '2026-10-14';

    private function employee(string $category): User
    {
        $user = User::factory()->create(['emp_category' => $category, 'account_type' => 'employee', 'status' => 'active']);

        EmployeeSchedule::create([
            'user_id' => $user->id, 'name' => 'Default', 'work_days' => ['Mon', 'Tue', 'Wed', 'Thu', 'Fri'],
            'time_in' => '08:00:00', 'time_out' => '17:00:00', 'lunch_start' => '12:00:00', 'lunch_end' => '13:00:00',
            'is_default' => true, 'effective_date' => '2026-01-01',
        ]);

        return $user;
    }

    private function suspension(array $attrs = []): Holiday
    {
        return Holiday::create($attrs + [
            'name' => 'Work suspension', 'holiday_date' => self::DAY, 'type' => 'work_suspension',
            'applies_to' => 'all', 'coverage' => 'full', 'is_recurring' => false, 'is_active' => true,
        ]);
    }

    private function punch(User $user, string ...$times): void
    {
        foreach ($times as $t) {
            BiometricLog::create([
                'device_employee_id' => (string) $user->id, 'user_id' => $user->id, 'log_datetime' => self::DAY." $t:00",
                'log_type' => 'auto', 'source' => 'biometric', 'is_resolved' => true, 'is_duplicate' => false,
            ]);
        }
    }

    private function record(User $user): DtrRecord
    {
        app(DTRService::class)->generate($user->id, self::DAY, self::DAY);

        return DtrRecord::where('user_id', $user->id)->where('work_date', self::DAY)->firstOrFail();
    }

    private function admin(): User
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::firstOrCreate(['name' => 'Administrator'])->id);

        return $user->fresh();
    }

    private function payload(array $over = []): array
    {
        return $over + [
            'name' => 'Typhoon', 'holiday_date' => self::DAY, 'type' => 'work_suspension', 'applies_to' => 'Plantilla Teaching',
            'coverage' => 'range', 'start_time' => '13:00', 'end_time' => '17:00', 'is_recurring' => false, 'is_active' => true,
        ];
    }

    // ── Resolver ────────────────────────────────────────────────────────────

    public function test_each_category_only_sees_rows_that_apply_to_it(): void
    {
        $this->suspension(['applies_to' => 'COS Teaching', 'name' => 'COS only']);
        $calendar = new HolidayCalendar();

        $this->assertSame('COS only', $calendar->forDate(self::DAY, 'COS Teaching')->name);
        $this->assertNull($calendar->forDate(self::DAY, 'Plantilla Teaching'));
        $this->assertNull($calendar->forDate(self::DAY, 'Plantilla Non-Teaching'));
        $this->assertNull($calendar->forDate(self::DAY, 'COS Non Teaching'));
        $this->assertNull($calendar->forDate(self::DAY, null));
        $this->assertNull($calendar->forDate(self::DAY, ''));
    }

    public function test_a_blank_category_only_receives_rows_for_everyone(): void
    {
        $this->suspension(['applies_to' => 'all', 'name' => 'Everyone']);

        $this->assertSame('Everyone', (new HolidayCalendar())->forDate(self::DAY, null)->name);
        $this->assertSame('Everyone', (new HolidayCalendar())->forDate(self::DAY, '')->name);
    }

    public function test_two_audiences_can_share_a_date_with_different_windows(): void
    {
        $this->suspension(['applies_to' => 'Plantilla Teaching', 'coverage' => 'pm', 'name' => 'Teaching pm']);
        $this->suspension(['applies_to' => 'Plantilla Non-Teaching', 'coverage' => 'am', 'name' => 'Staff am']);
        $calendar = new HolidayCalendar();

        $this->assertSame('Teaching pm', $calendar->forDate(self::DAY, 'Plantilla Teaching')->name);
        $this->assertSame('Staff am', $calendar->forDate(self::DAY, 'Plantilla Non-Teaching')->name);
    }

    public function test_for_one_employee_the_more_generous_of_everyone_and_category_rows_wins(): void
    {
        $this->suspension(['applies_to' => 'all', 'coverage' => 'pm', 'name' => 'Everyone pm']);
        $this->suspension(['applies_to' => 'COS Teaching', 'coverage' => 'full', 'name' => 'COS whole day']);

        $this->assertSame('COS whole day', (new HolidayCalendar())->forDate(self::DAY, 'COS Teaching')->name);
        $this->assertSame('Everyone pm', (new HolidayCalendar())->forDate(self::DAY, 'COS Non Teaching')->name);
    }

    // ── DTR ─────────────────────────────────────────────────────────────────

    public function test_a_whole_day_teaching_suspension_is_a_holiday_for_teachers_only(): void
    {
        $teacher = $this->employee('Plantilla Teaching');
        $staff   = $this->employee('Plantilla Non-Teaching');
        $this->suspension(['applies_to' => 'Plantilla Teaching']);

        $t = $this->record($teacher);
        $s = $this->record($staff);

        $this->assertSame('holiday', $t->attendance_status);
        $this->assertNotNull($t->holiday_id);
        $this->assertSame('absent', $s->attendance_status);
        $this->assertNull($s->holiday_id);
    }

    public function test_a_partial_non_teaching_suspension_shortens_only_the_staff_day(): void
    {
        $teacher = $this->employee('Plantilla Teaching');
        $staff   = $this->employee('COS Non Teaching');
        $this->suspension(['applies_to' => 'COS Non Teaching', 'coverage' => 'pm']);
        $this->punch($teacher, '08:00', '12:00');
        $this->punch($staff, '08:00', '12:00');

        $this->assertEquals(300, (float) $this->record($teacher)->undertime_minutes);   // normal 17:00 day
        $s = $this->record($staff);
        $this->assertEquals(0, (float) $s->undertime_minutes);                          // done at noon
        $this->assertEquals(4.0, (float) $s->hours_worked);
    }

    public function test_recompute_uses_the_employees_own_category(): void
    {
        $teacher = $this->employee('COS Teaching');
        $this->suspension(['applies_to' => 'Plantilla Teaching', 'coverage' => 'pm']);

        $record = DtrRecord::create(['user_id' => $teacher->id, 'work_date' => self::DAY, 'time_in_am' => '08:00:00', 'time_out_pm' => '12:00:00']);
        app(DTRService::class)->recompute($record->fresh());

        $this->assertEquals(300, (float) $record->fresh()->undertime_minutes);
    }

    // ── Leave without pay ───────────────────────────────────────────────────

    public function test_lwop_is_reduced_only_for_the_targeted_category(): void
    {
        $this->suspension(['applies_to' => 'COS Teaching', 'coverage' => 'pm']);

        $charge = function (string $category): float {
            $u = $this->employee($category);
            LeaveApplication::factory()->create([
                'user_id' => $u->id, 'status' => 'approved', 'is_without_pay' => true,
                'date_from' => self::DAY, 'date_to' => self::DAY, 'dates' => [self::DAY], 'days_applied' => 1,
            ]);

            return app(\App\Services\Payroll\Workbench\PayrollFeedService::class)->forUser($u, 2026, 11, 22000)['leave_lwop_days'];
        };

        $this->assertSame(0.5, $charge('COS Teaching'));
        $this->assertSame(1.0, $charge('Plantilla Teaching'));
    }

    // ── Prints ──────────────────────────────────────────────────────────────

    public function test_a_mixed_print_batch_carries_a_holiday_map_per_employee(): void
    {
        $teacher = $this->employee('Plantilla Teaching');
        $staff   = $this->employee('Plantilla Non-Teaching');
        $this->suspension(['applies_to' => 'Plantilla Teaching', 'name' => 'Teachers only']);

        $this->actingAs($this->admin())
            ->get(route('hr.dtr.print.batch', ['date_from' => self::DAY, 'date_to' => self::DAY]))
            ->assertInertia(function ($page) use ($teacher, $staff) {
                $employees = collect($page->toArray()['props']['employees'])->keyBy(fn ($e) => $e['user']['id']);

                $this->assertSame('Teachers only', $employees[$teacher->id]['holidays'][self::DAY]['name']);
                $this->assertEmpty($employees[$staff->id]['holidays']);
            });
    }

    // ── Request / job ───────────────────────────────────────────────────────

    public function test_a_single_print_uses_the_employees_own_holidays(): void
    {
        $teacher = $this->employee('Plantilla Teaching');
        $staff   = $this->employee('Plantilla Non-Teaching');
        $this->suspension(['applies_to' => 'Plantilla Teaching', 'name' => 'Teachers only']);
        $admin = $this->admin();

        $this->actingAs($admin)->get(route('hr.dtr.print', [$teacher, 'month' => '2026-10']))
            ->assertInertia(fn ($page) => $page->where('holidays.'.self::DAY.'.name', 'Teachers only'));

        $this->actingAs($admin)->get(route('hr.dtr.print', [$staff, 'month' => '2026-10']))
            ->assertInertia(fn ($page) => $page->has('holidays', 0));
    }

    public function test_only_work_suspensions_keep_a_narrow_audience(): void
    {
        $this->actingAs($this->admin())
            ->post(route('hr.holidays.store'), $this->payload(['type' => 'special_non_working', 'coverage' => 'full']))
            ->assertSessionHasNoErrors();

        $this->assertSame('all', Holiday::firstOrFail()->applies_to);
    }

    public function test_unknown_audience_is_rejected(): void
    {
        $this->actingAs($this->admin())
            ->post(route('hr.holidays.store'), $this->payload(['applies_to' => 'Janitor']))
            ->assertSessionHasErrors('applies_to');
    }

    public function test_the_same_date_and_type_is_allowed_for_different_audiences_but_not_the_same_one(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin)->post(route('hr.holidays.store'), $this->payload())->assertSessionHasNoErrors();
        $this->actingAs($admin)->post(route('hr.holidays.store'), $this->payload(['applies_to' => 'Plantilla Non-Teaching']))
            ->assertSessionHasNoErrors();
        $this->actingAs($admin)->post(route('hr.holidays.store'), $this->payload())
            ->assertSessionHasErrors('holiday_date');

        $this->assertSame(2, Holiday::count());
    }

    public function test_the_refresh_job_is_limited_to_the_audience(): void
    {
        Bus::fake();

        $this->actingAs($this->admin())->post(route('hr.holidays.store'), $this->payload());

        Bus::assertDispatched(RegenerateDtrForHoliday::class, fn ($job) => $job->audiences === ['Plantilla Teaching']);
    }

    public function test_changing_the_audience_refreshes_both_the_old_and_the_new_audience(): void
    {
        $holiday = $this->suspension(['applies_to' => 'Plantilla Teaching']);
        Bus::fake();

        $this->actingAs($this->admin())
            ->put(route('hr.holidays.update', $holiday), $this->payload(['applies_to' => 'COS Teaching']));

        Bus::assertDispatched(RegenerateDtrForHoliday::class, fn ($job) => collect($job->audiences)->sort()->values()->all() === ['COS Teaching', 'Plantilla Teaching']);
    }

    public function test_the_job_only_touches_records_of_the_audience(): void
    {
        $teacher = $this->employee('Plantilla Teaching');
        $staff   = $this->employee('Plantilla Non-Teaching');
        $this->punch($teacher, '08:00', '12:00');
        $this->punch($staff, '08:00', '12:00');
        $this->record($teacher);
        $this->record($staff);
        DtrRecord::query()->update(['undertime_minutes' => 999]);   // sentinel: untouched rows keep it

        $this->suspension(['applies_to' => 'Plantilla Teaching', 'coverage' => 'pm']);
        RegenerateDtrForHoliday::dispatchSync([self::DAY], 'Typhoon', null, ['Plantilla Teaching']);

        $this->assertEquals(0, (float) DtrRecord::where('user_id', $teacher->id)->value('undertime_minutes'));
        $this->assertEquals(999, (float) DtrRecord::where('user_id', $staff->id)->value('undertime_minutes'));
    }

    // ── Academic Calendar ───────────────────────────────────────────────────

    public function test_a_teaching_suspension_is_recorded_as_a_campus_wide_class_suspension(): void
    {
        $this->actingAs($admin = $this->admin())->post(route('hr.holidays.store'), $this->payload());

        $holiday = Holiday::firstOrFail();
        $event   = SchoolCalendarEvent::firstOrFail();

        $this->assertSame($holiday->id, $event->holiday_id);
        $this->assertSame('suspension', $event->event_type);
        $this->assertNull($event->grade_level);
        $this->assertSame(self::DAY, $event->date->toDateString());
        $this->assertSame('13:00', substr($event->start_time, 0, 5));
        $this->assertSame('17:00', substr($event->end_time, 0, 5));
        $this->assertSame('Typhoon', $event->title);
        $this->assertSame($admin->id, $event->created_by);
    }

    public function test_half_day_and_whole_day_coverage_map_to_calendar_windows(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin)->post(route('hr.holidays.store'), $this->payload(['applies_to' => 'all', 'coverage' => 'am']));
        $am = SchoolCalendarEvent::firstOrFail();
        $this->assertSame(['00:00', '12:00'], [substr($am->start_time, 0, 5), substr($am->end_time, 0, 5)]);

        $this->actingAs($admin)->post(route('hr.holidays.store'), $this->payload(['applies_to' => 'COS Teaching', 'coverage' => 'pm']));
        $pm = SchoolCalendarEvent::where('holiday_id', '!=', $am->holiday_id)->firstOrFail();
        $this->assertSame(['12:00', '23:59'], [substr($pm->start_time, 0, 5), substr($pm->end_time, 0, 5)]);

        $this->actingAs($admin)->post(route('hr.holidays.store'), $this->payload(['applies_to' => 'Plantilla Teaching', 'coverage' => 'full']));
        $full = SchoolCalendarEvent::whereNull('start_time')->firstOrFail();
        $this->assertNull($full->end_time);
    }

    public function test_non_teaching_suspensions_and_other_types_are_not_recorded(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin)->post(route('hr.holidays.store'), $this->payload(['applies_to' => 'Plantilla Non-Teaching']));
        $this->actingAs($admin)->post(route('hr.holidays.store'), $this->payload(['applies_to' => 'COS Non Teaching']));
        $this->actingAs($admin)->post(route('hr.holidays.store'), $this->payload(['type' => 'special_non_working', 'coverage' => 'full', 'holiday_date' => '2026-10-15']));

        $this->assertSame(0, SchoolCalendarEvent::count());
    }

    public function test_editing_keeps_the_calendar_entry_in_step(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin)->post(route('hr.holidays.store'), $this->payload());
        $holiday = Holiday::firstOrFail();

        // Moved and re-timed: same single entry, updated.
        $this->actingAs($admin)->put(route('hr.holidays.update', $holiday), $this->payload(['holiday_date' => '2026-10-15', 'start_time' => '14:00', 'end_time' => '17:00']));
        $this->assertSame(1, SchoolCalendarEvent::count());
        $event = SchoolCalendarEvent::firstOrFail();
        $this->assertSame('2026-10-15', $event->date->toDateString());
        $this->assertSame('14:00', substr($event->start_time, 0, 5));

        // Narrowed to non-teaching: the entry goes away.
        $this->actingAs($admin)->put(route('hr.holidays.update', $holiday), $this->payload(['applies_to' => 'Plantilla Non-Teaching', 'holiday_date' => '2026-10-15']));
        $this->assertSame(0, SchoolCalendarEvent::count());

        // Back to teachers, then deactivated: gone again.
        $this->actingAs($admin)->put(route('hr.holidays.update', $holiday), $this->payload(['holiday_date' => '2026-10-15']));
        $this->assertSame(1, SchoolCalendarEvent::count());
        $this->actingAs($admin)->put(route('hr.holidays.update', $holiday), $this->payload(['holiday_date' => '2026-10-15', 'is_active' => false]));
        $this->assertSame(0, SchoolCalendarEvent::count());
    }

    public function test_deleting_the_suspension_removes_the_calendar_entry(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin)->post(route('hr.holidays.store'), $this->payload());
        $this->assertSame(1, SchoolCalendarEvent::count());

        $this->actingAs($admin)->delete(route('hr.holidays.destroy', Holiday::firstOrFail()));

        $this->assertSame(0, SchoolCalendarEvent::count());
    }

    public function test_an_automatic_entry_cannot_be_deleted_from_the_academic_calendar(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin)->post(route('hr.holidays.store'), $this->payload());
        $event = SchoolCalendarEvent::firstOrFail();

        $this->actingAs($admin)->delete(route('academic-calendar.destroy', $event))
            ->assertSessionHas('error');

        $this->assertSame(1, SchoolCalendarEvent::count());
    }

    public function test_manual_calendar_entries_are_still_deletable(): void
    {
        $admin = $this->admin();
        $event = SchoolCalendarEvent::create([
            'date' => self::DAY, 'event_type' => 'holiday', 'title' => 'Manual', 'created_by' => $admin->id,
        ]);

        $this->actingAs($admin)->delete(route('academic-calendar.destroy', $event));

        $this->assertSame(0, SchoolCalendarEvent::count());
    }
}
