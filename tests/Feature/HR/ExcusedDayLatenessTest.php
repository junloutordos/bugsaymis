<?php

namespace Tests\Feature\HR;

use App\Models\HR\BiometricLog;
use App\Models\HR\DtrRecord;
use App\Models\HR\EmployeeSchedule;
use App\Models\HR\Holiday;
use App\Models\User;
use App\Services\HR\DTRService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Employees who report on a whole-day holiday or work suspension are not measured for
 * late/undertime (nothing is scheduled), but their punches and hours are recorded.
 * Schedule: Mon-Fri 08:00-17:00, lunch 12:00-13:00. 2026-10-14 is a Wednesday.
 */
class ExcusedDayLatenessTest extends TestCase
{
    use RefreshDatabase;

    private const DAY = '2026-10-14';

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create(['emp_category' => 'Plantilla Non-Teaching', 'account_type' => 'employee', 'status' => 'active']);

        EmployeeSchedule::create([
            'user_id' => $this->user->id, 'name' => 'Default', 'work_days' => ['Mon', 'Tue', 'Wed', 'Thu', 'Fri'],
            'time_in' => '08:00:00', 'time_out' => '17:00:00', 'lunch_start' => '12:00:00', 'lunch_end' => '13:00:00',
            'is_default' => true, 'effective_date' => '2026-01-01',
        ]);
    }

    private function holiday(string $type, array $over = []): Holiday
    {
        return Holiday::create($over + [
            'name' => 'Day off', 'holiday_date' => self::DAY, 'type' => $type, 'applies_to' => 'all',
            'coverage' => 'full', 'is_recurring' => false, 'is_active' => true,
        ]);
    }

    /** Arrives 09:30, back from lunch 13:20, leaves 16:00: 90 min late + 60 min undertime on a normal day. */
    private function reportLateAndLeaveEarly(): void
    {
        foreach (['09:30', '12:00', '13:20', '16:00'] as $t) {
            BiometricLog::create([
                'device_employee_id' => (string) $this->user->id, 'user_id' => $this->user->id, 'log_datetime' => self::DAY." $t:00",
                'log_type' => 'auto', 'source' => 'biometric', 'is_resolved' => true, 'is_duplicate' => false,
            ]);
        }
    }

    private function generate(): DtrRecord
    {
        app(DTRService::class)->generate($this->user->id, self::DAY, self::DAY);

        return DtrRecord::where('user_id', $this->user->id)->where('work_date', self::DAY)->firstOrFail();
    }

    public function test_a_normal_day_is_still_measured(): void
    {
        $this->reportLateAndLeaveEarly();

        $r = $this->generate();

        $this->assertEquals(110, (float) $r->late_minutes);       // 90 at arrival + 20 back from lunch
        $this->assertEquals(60, (float) $r->undertime_minutes);
    }

    public function test_reporting_on_a_regular_holiday_is_not_measured_but_is_recorded(): void
    {
        $this->holiday('regular');
        $this->reportLateAndLeaveEarly();

        $r = $this->generate();

        $this->assertSame('holiday_regular', $r->day_type);
        $this->assertEquals(0, (float) $r->late_minutes);
        $this->assertEquals(0, (float) $r->undertime_minutes);
        $this->assertSame('09:30:00', $r->time_in_am);
        $this->assertSame('16:00:00', $r->time_out_pm);
        $this->assertGreaterThan(0, (float) $r->hours_worked);
    }

    public function test_reporting_on_a_special_holiday_is_not_measured(): void
    {
        $this->holiday('special_non_working');
        $this->reportLateAndLeaveEarly();

        $r = $this->generate();

        $this->assertEquals(0, (float) $r->late_minutes);
        $this->assertEquals(0, (float) $r->undertime_minutes);
    }

    public function test_reporting_on_a_whole_day_work_suspension_is_not_measured(): void
    {
        $this->holiday('work_suspension');
        $this->reportLateAndLeaveEarly();

        $r = $this->generate();

        $this->assertSame('holiday_special', $r->day_type);
        $this->assertEquals(0, (float) $r->late_minutes);
        $this->assertEquals(0, (float) $r->undertime_minutes);
    }

    public function test_a_suspension_for_another_category_does_not_excuse_the_employee(): void
    {
        $this->holiday('work_suspension', ['applies_to' => 'COS Teaching']);
        $this->reportLateAndLeaveEarly();

        $r = $this->generate();

        $this->assertEquals(110, (float) $r->late_minutes);
        $this->assertEquals(60, (float) $r->undertime_minutes);
    }

    public function test_a_partial_suspension_is_still_measured_against_the_shortened_day(): void
    {
        $this->holiday('work_suspension', ['coverage' => 'pm']);
        $this->reportLateAndLeaveEarly();

        $r = $this->generate();

        $this->assertSame('regular', $r->day_type);
        $this->assertEquals(90, (float) $r->late_minutes);   // arrival only; the afternoon is excused
    }

    public function test_recompute_also_leaves_an_excused_day_unmeasured(): void
    {
        $this->holiday('regular');
        $record = DtrRecord::create([
            'user_id' => $this->user->id, 'work_date' => self::DAY, 'day_type' => 'holiday_regular',
            'time_in_am' => '09:30:00', 'time_out_pm' => '16:00:00',
        ]);

        app(DTRService::class)->recompute($record->fresh());
        $record->refresh();

        $this->assertEquals(0, (float) $record->late_minutes);
        $this->assertEquals(0, (float) $record->undertime_minutes);
    }

    public function test_punch_feedback_is_skipped_on_an_excused_day(): void
    {
        $this->holiday('work_suspension');
        DtrRecord::create(['user_id' => $this->user->id, 'work_date' => self::DAY, 'time_in_am' => '09:30:00']);

        $this->assertNull(app(DTRService::class)->summaryForPunch($this->user->id, self::DAY, 'time_in_am'));
    }
}
