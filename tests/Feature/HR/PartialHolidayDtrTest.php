<?php

namespace Tests\Feature\HR;

use App\Models\HR\BiometricLog;
use App\Models\HR\DtrRecord;
use App\Models\HR\EmployeeSchedule;
use App\Models\HR\Holiday;
use App\Models\User;
use App\Services\HR\DTRService;
use App\Services\HR\HolidayCalendar;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Half-day / time-range holidays and work suspensions in the DTR.
 * Schedule: Mon-Fri 08:00-17:00, lunch 12:00-13:00. 2026-10-14 is a Wednesday.
 */
class PartialHolidayDtrTest extends TestCase
{
    use RefreshDatabase;

    private const DAY = '2026-10-14';

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create(['emp_category' => 'Plantilla Non-Teaching']);

        EmployeeSchedule::create([
            'user_id'        => $this->user->id,
            'name'           => 'Default Mon-Fri',
            'work_days'      => ['Mon', 'Tue', 'Wed', 'Thu', 'Fri'],
            'time_in'        => '08:00:00',
            'time_out'       => '17:00:00',
            'lunch_start'    => '12:00:00',
            'lunch_end'      => '13:00:00',
            'is_default'     => true,
            'effective_date' => '2026-01-01',
        ]);
    }

    private function holiday(array $attrs = []): Holiday
    {
        return Holiday::create($attrs + [
            'name'         => 'Test Holiday',
            'holiday_date' => self::DAY,
            'type'         => 'special_non_working',
            'coverage'     => 'full',
            'is_recurring' => false,
            'is_active'    => true,
        ]);
    }

    private function punch(string ...$times): void
    {
        foreach ($times as $time) {
            BiometricLog::create([
                'device_employee_id' => (string) $this->user->id,
                'user_id'            => $this->user->id,
                'log_datetime'       => self::DAY . " {$time}:00",
                'log_type'           => 'auto',
                'source'             => 'biometric',
                'is_resolved'        => true,
                'is_duplicate'       => false,
            ]);
        }
    }

    private function record(): DtrRecord
    {
        app(DTRService::class)->generate($this->user->id, self::DAY, self::DAY);

        return DtrRecord::where('user_id', $this->user->id)->where('work_date', self::DAY)->firstOrFail();
    }

    // ── Afternoon holiday (work until 12:00 NN) ─────────────────────────────

    public function test_afternoon_holiday_leaving_at_noon_is_not_undertime_and_lunch_is_not_deducted(): void
    {
        $holiday = $this->holiday(['coverage' => 'pm']);
        $this->punch('08:00', '12:00');

        $r = $this->record();

        $this->assertSame('regular', $r->day_type);
        $this->assertSame($holiday->id, $r->holiday_id);
        $this->assertSame('present', $r->attendance_status);
        $this->assertEquals(0, (float) $r->late_minutes);
        $this->assertEquals(0, (float) $r->undertime_minutes);
        $this->assertEquals(4.0, (float) $r->hours_worked);
    }

    public function test_afternoon_holiday_leaving_before_noon_is_undertime_against_noon(): void
    {
        $this->holiday(['coverage' => 'pm']);
        $this->punch('08:20', '11:30');

        $r = $this->record();

        $this->assertEquals(20, (float) $r->late_minutes);
        $this->assertEquals(30, (float) $r->undertime_minutes);
        $this->assertSame('present', $r->attendance_status);
    }

    public function test_afternoon_holiday_without_punches_is_absent_not_holiday(): void
    {
        $this->holiday(['coverage' => 'pm']);

        $this->assertSame('absent', $this->record()->attendance_status);
    }

    // ── Morning holiday (work from 1:00 PM) ─────────────────────────────────

    public function test_morning_holiday_arriving_at_lunch_end_is_on_time(): void
    {
        $this->holiday(['coverage' => 'am']);
        $this->punch('13:00', '17:00');

        $r = $this->record();

        $this->assertSame('regular', $r->day_type);
        $this->assertSame('present', $r->attendance_status);
        $this->assertEquals(0, (float) $r->late_minutes);
        $this->assertEquals(0, (float) $r->undertime_minutes);
        $this->assertEquals(4.0, (float) $r->hours_worked);
    }

    public function test_morning_holiday_is_late_after_one_pm_and_undertime_before_five(): void
    {
        $this->holiday(['coverage' => 'am']);
        $this->punch('13:20', '16:45');

        $r = $this->record();

        $this->assertEquals(20, (float) $r->late_minutes);
        $this->assertEquals(15, (float) $r->undertime_minutes);
    }

    public function test_morning_holiday_morning_arrival_is_never_late(): void
    {
        $this->holiday(['coverage' => 'am']);
        $this->punch('10:00', '17:00');   // came in during the excused morning

        $r = $this->record();

        $this->assertEquals(0, (float) $r->late_minutes);
        $this->assertSame('present', $r->attendance_status);
    }

    // ── Custom range / work suspension ──────────────────────────────────────

    public function test_work_suspension_from_two_pm_moves_the_expected_departure(): void
    {
        $this->holiday(['type' => 'work_suspension', 'coverage' => 'range', 'start_time' => '14:00', 'end_time' => '17:00']);
        $this->punch('08:00', '14:00');

        $r = $this->record();

        $this->assertSame('regular', $r->day_type);
        $this->assertEquals(0, (float) $r->undertime_minutes);
        $this->assertEquals(5.0, (float) $r->hours_worked);   // 08:00-14:00 less the one-hour lunch
        $this->assertSame('present', $r->attendance_status);
    }

    public function test_work_suspension_leaving_before_the_window_is_undertime_to_the_window_start(): void
    {
        $this->holiday(['type' => 'work_suspension', 'coverage' => 'range', 'start_time' => '14:00', 'end_time' => '17:00']);
        $this->punch('08:00', '13:30');

        $this->assertEquals(30, (float) $this->record()->undertime_minutes);
    }

    public function test_whole_day_work_suspension_behaves_like_a_holiday(): void
    {
        $holiday = $this->holiday(['type' => 'work_suspension']);

        $r = $this->record();

        $this->assertSame('holiday_special', $r->day_type);
        $this->assertSame('holiday', $r->attendance_status);
        $this->assertSame($holiday->id, $r->holiday_id);
    }

    public function test_a_range_covering_the_whole_working_day_acts_as_a_whole_day_holiday(): void
    {
        $this->holiday(['coverage' => 'range', 'start_time' => '06:00', 'end_time' => '19:00']);

        $r = $this->record();

        $this->assertSame('holiday_special', $r->day_type);
        $this->assertSame('holiday', $r->attendance_status);
    }

    // ── Regressions ─────────────────────────────────────────────────────────

    public function test_whole_day_regular_holiday_is_unchanged(): void
    {
        $this->holiday(['type' => 'regular']);

        $r = $this->record();

        $this->assertSame('holiday_regular', $r->day_type);
        $this->assertSame('holiday', $r->attendance_status);
    }

    public function test_special_working_and_local_holidays_do_not_touch_the_dtr(): void
    {
        $this->holiday(['type' => 'special_working', 'coverage' => 'pm']);
        $this->punch('08:00', '12:00');

        $r = $this->record();

        $this->assertNull($r->holiday_id);
        $this->assertEquals(300, (float) $r->undertime_minutes);   // still measured against 17:00
    }

    public function test_an_ordinary_day_is_unaffected(): void
    {
        $this->punch('08:00', '12:00', '13:00', '17:00');

        $r = $this->record();

        $this->assertNull($r->holiday_id);
        $this->assertEquals(0, (float) $r->late_minutes);
        $this->assertEquals(0, (float) $r->undertime_minutes);
        $this->assertEquals(8.0, (float) $r->hours_worked);
    }

    // ── recompute() / summaryForPunch() ─────────────────────────────────────

    public function test_recompute_applies_the_holiday_to_a_manually_corrected_record(): void
    {
        $this->holiday(['coverage' => 'pm']);

        $record = DtrRecord::create([
            'user_id'    => $this->user->id,
            'work_date'  => self::DAY,
            'time_in_am' => '08:00:00',
            'time_out_pm' => '12:00:00',
        ]);

        app(DTRService::class)->recompute($record->fresh());
        $record->refresh();

        $this->assertEquals(0, (float) $record->undertime_minutes);
        $this->assertEquals(4.0, (float) $record->hours_worked);
        $this->assertSame('present', $record->attendance_status);
    }

    public function test_punch_summary_judges_a_noon_departure_against_the_shortened_day(): void
    {
        $this->holiday(['coverage' => 'pm']);
        DtrRecord::create(['user_id' => $this->user->id, 'work_date' => self::DAY, 'time_out_pm' => '12:00:00']);

        $summary = app(DTRService::class)->summaryForPunch($this->user->id, self::DAY, 'time_out_pm');

        $this->assertSame('on_time', $summary['status']);
    }

    public function test_punch_summary_is_regular_without_a_holiday(): void
    {
        DtrRecord::create(['user_id' => $this->user->id, 'work_date' => self::DAY, 'time_out_pm' => '12:00:00']);

        $summary = app(DTRService::class)->summaryForPunch($this->user->id, self::DAY, 'time_out_pm');

        $this->assertSame('undertime', $summary['status']);
        $this->assertSame(300, $summary['minutes']);
    }

    // ── HolidayCalendar ─────────────────────────────────────────────────────

    public function test_recurring_holidays_apply_from_their_own_year_onward_only(): void
    {
        $this->holiday(['holiday_date' => '2025-10-14', 'type' => 'regular', 'is_recurring' => true]);
        $calendar = new HolidayCalendar();

        $this->assertNotNull($calendar->forDate('2026-10-14', null));
        $this->assertNotNull($calendar->forDate('2025-10-14', null));
        $this->assertNull($calendar->forDate('2024-10-14', null));
        $this->assertNull($calendar->forDate('2026-10-15', null));
    }

    public function test_recurring_holiday_marks_a_later_years_dtr_day_as_a_holiday(): void
    {
        $this->holiday(['holiday_date' => '2025-10-14', 'type' => 'regular', 'is_recurring' => true]);

        $this->assertSame('holiday_regular', $this->record()->day_type);
    }

    public function test_inactive_holidays_are_ignored(): void
    {
        $this->holiday(['is_active' => false]);

        $this->assertNull((new HolidayCalendar())->forDate(self::DAY, null));
    }

    public function test_a_whole_day_holiday_beats_a_partial_one_on_the_same_date(): void
    {
        $this->holiday(['type' => 'work_suspension', 'coverage' => 'pm', 'name' => 'Suspension']);
        $this->holiday(['type' => 'special_non_working', 'coverage' => 'full', 'name' => 'Whole day']);

        $this->assertSame('Whole day', (new HolidayCalendar())->forDate(self::DAY, null)->name);
    }

    public function test_an_exact_date_row_beats_a_yearly_repeat_of_the_same_type(): void
    {
        $this->holiday(['holiday_date' => '2025-10-14', 'is_recurring' => true, 'coverage' => 'full', 'name' => 'Repeating']);
        $this->holiday(['holiday_date' => '2026-10-14', 'coverage' => 'am', 'name' => 'This year']);

        $this->assertSame('This year', (new HolidayCalendar())->forDate(self::DAY, null)->name);
    }
}
