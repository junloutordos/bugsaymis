<?php

namespace Tests\Feature\Payroll;

use App\Models\HR\Holiday;
use App\Models\HR\LeaveApplication;
use App\Models\User;
use App\Services\Library\LibraryOverdueService;
use App\Services\Payroll\Workbench\PayrollFeedService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Leave-without-pay and library overdue counting around half-day / time-range holidays.
 * October 2026: the 5th is a Monday.
 */
class PayrollFeedPartialHolidayTest extends TestCase
{
    use RefreshDatabase;

    private function lwopDays(array $dates): float
    {
        $u = User::factory()->create(['emp_category' => 'Plantilla Teaching', 'account_type' => 'employee', 'status' => 'active']);
        LeaveApplication::factory()->create([
            'user_id' => $u->id, 'status' => 'approved', 'is_without_pay' => true,
            'date_from' => $dates[0], 'date_to' => end($dates), 'dates' => $dates, 'days_applied' => count($dates),
        ]);

        return app(PayrollFeedService::class)->forUser($u, 2026, 11, 22000)['leave_lwop_days'];
    }

    private function holiday(array $attrs): Holiday
    {
        return Holiday::create($attrs + [
            'name' => 'Partial', 'holiday_date' => '2026-10-06', 'type' => 'special_non_working',
            'coverage' => 'full', 'is_recurring' => false, 'is_active' => true,
        ]);
    }

    public function test_leave_on_a_half_day_holiday_is_charged_half_a_day(): void
    {
        $this->holiday(['coverage' => 'pm']);

        $this->assertSame(1.5, $this->lwopDays(['2026-10-05', '2026-10-06']));   // Mon full + Tue half
    }

    public function test_morning_holiday_is_also_half_a_day(): void
    {
        $this->holiday(['coverage' => 'am']);

        $this->assertSame(0.5, $this->lwopDays(['2026-10-06']));
    }

    public function test_time_range_holiday_charges_the_remaining_share_of_the_day(): void
    {
        $this->holiday(['type' => 'work_suspension', 'coverage' => 'range', 'start_time' => '16:00', 'end_time' => '17:00']);

        $this->assertSame(0.875, $this->lwopDays(['2026-10-06']));
    }

    public function test_whole_day_holiday_is_still_not_charged(): void
    {
        $this->holiday(['coverage' => 'full']);

        $this->assertSame(1.0, $this->lwopDays(['2026-10-05', '2026-10-06']));
    }

    public function test_a_recurring_holiday_applies_in_later_years(): void
    {
        $this->holiday(['holiday_date' => '2025-10-06', 'is_recurring' => true, 'coverage' => 'pm']);

        $this->assertSame(0.5, $this->lwopDays(['2026-10-06']));
    }

    public function test_a_half_day_holiday_does_not_close_the_library(): void
    {
        $this->holiday(['type' => 'regular', 'holiday_date' => '2026-10-06', 'coverage' => 'pm']);
        $this->holiday(['type' => 'regular', 'holiday_date' => '2026-10-07', 'coverage' => 'full', 'name' => 'Closed']);

        // Due Mon 5th, returned Thu 8th: Tue 6th counts, Wed 7th (closed) does not, Thu 8th counts.
        $borrowing = (object) ['due_date' => '2026-10-05', 'return_date' => '2026-10-08'];
        app(LibraryOverdueService::class)->annotate(collect([$borrowing]));

        $this->assertSame(2, $borrowing->overdue_days);
    }
}
