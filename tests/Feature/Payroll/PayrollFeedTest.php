<?php

namespace Tests\Feature\Payroll;

use App\Models\HR\Holiday;
use App\Models\HR\LeaveApplication;
use App\Models\HR\LeaveTardinessDeduction;
use App\Models\Payroll\PayrollSalaryBasis;
use App\Models\User;
use App\Services\Payroll\Workbench\PayrollFeedService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PayrollFeedTest extends TestCase
{
    use RefreshDatabase;

    private function user(): User
    {
        return User::factory()->create(['emp_category' => 'Plantilla Teaching', 'account_type' => 'employee', 'status' => 'active']);
    }

    private function ltd(User $u, int $year, int $month, string $status, float $amount, float $lwop, int $rev = 1): LeaveTardinessDeduction
    {
        return LeaveTardinessDeduction::create([
            'user_id' => $u->id, 'year' => $year, 'month' => $month, 'revision' => $rev, 'basis' => 'salary',
            'status' => $status, 'salary_deduction_amount' => $amount, 'lwop_days' => $lwop,
        ]);
    }

    private function feed(User $u, int $y = 2026, int $m = 11, ?float $salary = null): array
    {
        return app(PayrollFeedService::class)->forUser($u, $y, $m, $salary);
    }

    private function leave(User $u, array $dates, bool $withoutPay = true, string $status = 'approved', float $days = null): LeaveApplication
    {
        return LeaveApplication::factory()->create([
            'user_id' => $u->id, 'status' => $status, 'is_without_pay' => $withoutPay,
            'date_from' => $dates[0], 'date_to' => end($dates), 'dates' => $dates, 'days_applied' => $days ?? count($dates),
        ]);
    }

    public function test_posted_deduction_of_the_previous_month_feeds_amount_and_lwop_days(): void
    {
        $u = $this->user();
        $this->ltd($u, 2026, 10, 'posted', 123.45, 0.083);                // Nov payroll reads October

        $f = $this->feed($u, 2026, 11, 22000);
        $this->assertTrue($f['posted']);
        $this->assertSame(123.45, $f['tardiness_amount']);
        $this->assertSame(0.083, $f['lwop_days']);
    }

    public function test_draft_or_voided_without_replacement_feeds_zero_and_is_not_posted(): void
    {
        $u = $this->user();
        $this->ltd($u, 2026, 10, 'draft', 50, 0.1);
        $f = $this->feed($u, 2026, 11, 22000);
        $this->assertFalse($f['posted']);
        $this->assertSame(0.0, $f['tardiness_amount']);

        $v = $this->user();
        $this->ltd($v, 2026, 10, 'voided', 80, 0.2);
        $this->assertSame(0.0, $this->feed($v, 2026, 11, 22000)['tardiness_amount']);
    }

    public function test_a_posted_revision_after_a_void_is_the_one_used(): void
    {
        $u = $this->user();
        $this->ltd($u, 2026, 10, 'voided', 80, 0.2, 1);
        $this->ltd($u, 2026, 10, 'posted', 40, 0.1, 2);

        $f = $this->feed($u, 2026, 11, 22000);
        $this->assertSame(40.0, $f['tardiness_amount']);
        $this->assertSame(0.1, $f['lwop_days']);
    }

    public function test_other_months_are_ignored(): void
    {
        $u = $this->user();
        $this->ltd($u, 2026, 9, 'posted', 99, 0.5);
        $this->assertFalse($this->feed($u, 2026, 11, 22000)['posted']);
    }

    public function test_approved_without_pay_leave_in_the_previous_month_adds_lwop_days_and_amount(): void
    {
        $u = $this->user();
        $this->leave($u, ['2026-10-05', '2026-10-06', '2026-10-07']);        // Mon–Wed

        $f = $this->feed($u, 2026, 11, 22000);                               // daily = 1000.00
        $this->assertSame(3.0, $f['leave_lwop_days']);
        $this->assertSame(3000.0, $f['leave_lwop_amount']);
        $this->assertSame(3.0, $f['lwop_days']);
    }

    public function test_weekends_and_holidays_inside_the_leave_are_not_counted(): void
    {
        $u = $this->user();
        Holiday::create(['name' => 'Test Holiday', 'holiday_date' => '2026-10-06', 'type' => 'regular', 'is_recurring' => false, 'is_active' => true]);
        $this->leave($u, ['2026-10-02', '2026-10-03', '2026-10-05', '2026-10-06']);   // Fri, Sat, Mon, Tue(holiday)

        $this->assertSame(2.0, $this->feed($u, 2026, 11, 22000)['leave_lwop_days']);
    }

    public function test_pending_rejected_and_with_pay_leave_are_ignored(): void
    {
        $u = $this->user();
        $this->leave($u, ['2026-10-05'], true, 'pending');
        $this->leave($u, ['2026-10-06'], true, 'rejected');
        $this->leave($u, ['2026-10-07'], false, 'approved');

        $this->assertSame(0.0, $this->feed($u, 2026, 11, 22000)['leave_lwop_days']);
    }

    public function test_leave_dates_outside_the_previous_month_are_ignored(): void
    {
        $u = $this->user();
        $this->leave($u, ['2026-09-30', '2026-10-01', '2026-11-02']);

        $this->assertSame(1.0, $this->feed($u, 2026, 11, 22000)['leave_lwop_days']);
    }

    public function test_salary_is_resolved_from_salary_basis_when_not_given(): void
    {
        $u = $this->user();
        PayrollSalaryBasis::create(['user_id' => $u->id, 'monthly_rate' => 44000, 'effective_from' => '2026-01-01', 'source' => 'manual']);
        $this->leave($u, ['2026-10-05']);

        $this->assertSame(2000.0, $this->feed($u)['leave_lwop_amount']);
    }

    public function test_attendance_month_rolls_back_across_the_year_boundary(): void
    {
        $this->assertSame([2026, 12], app(PayrollFeedService::class)->attendanceMonth(2027, 1));
        $this->assertSame([2026, 10], app(PayrollFeedService::class)->attendanceMonth(2026, 11));
    }

    public function test_a_leave_date_that_also_has_minutes_is_not_counted_twice(): void
    {
        $u = $this->user();
        $d = $this->ltd($u, 2026, 10, 'posted', 10, 0.05);
        $d->lines()->create(['work_date' => '2026-10-05', 'late_minutes' => 20, 'undertime_minutes' => 0, 'is_excluded' => false, 'charge_to' => 'VL']);
        $this->leave($u, ['2026-10-05', '2026-10-06']);

        $f = $this->feed($u, 2026, 11, 22000);
        $this->assertSame(1.0, $f['leave_lwop_days']);          // 10-05 stays with the minutes deduction
        $this->assertSame(1.05, $f['lwop_days']);
    }
}
