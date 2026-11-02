<?php

namespace Tests\Feature\Payroll;

use App\Models\HR\DtrRecord;
use App\Models\HR\LeaveTardinessDeduction;
use App\Models\User;
use App\Services\Payroll\Workbench\PayrollGateService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PayrollGateTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $cat = 'Plantilla Teaching'): User
    {
        return User::factory()->create(['emp_category' => $cat, 'account_type' => 'employee', 'status' => 'active']);
    }

    private function dtr(User $u, string $date, float $late, bool $locked = true): void
    {
        DtrRecord::create(['user_id' => $u->id, 'work_date' => $date, 'late_minutes' => $late, 'undertime_minutes' => 0, 'is_locked' => $locked]);
    }

    private function gate(): array
    {
        return app(PayrollGateService::class)->check(2026, 11);            // reads October attendance
    }

    private function codes(array $g): array
    {
        return array_column($g['issues'], 'code');
    }

    public function test_locked_dtr_and_posted_deductions_pass(): void
    {
        $u = $this->user();
        $this->dtr($u, '2026-10-05', 10);
        LeaveTardinessDeduction::create(['user_id' => $u->id, 'year' => 2026, 'month' => 10, 'revision' => 1, 'basis' => 'salary', 'status' => 'posted']);

        $g = $this->gate();
        $this->assertTrue($g['ok']);
        $this->assertSame([], $g['issues']);
    }

    public function test_an_unlocked_dtr_day_in_the_attendance_month_is_reported(): void
    {
        $u = $this->user();
        $this->dtr($u, '2026-10-05', 0, false);

        $g = $this->gate();
        $this->assertFalse($g['ok']);
        $this->assertSame(['dtr_unlocked'], $this->codes($g));
        $this->assertSame(1, $g['issues'][0]['count']);
    }

    public function test_unlocked_days_in_other_months_or_for_non_plantilla_are_ignored(): void
    {
        $u = $this->user();
        $this->dtr($u, '2026-09-30', 0, false);
        $cos = $this->user('COS Teaching');
        $this->dtr($cos, '2026-10-05', 0, false);

        $this->assertTrue($this->gate()['ok']);
    }

    public function test_employee_with_minutes_but_only_a_draft_deduction_is_unposted(): void
    {
        $u = $this->user();
        $this->dtr($u, '2026-10-05', 15);
        LeaveTardinessDeduction::create(['user_id' => $u->id, 'year' => 2026, 'month' => 10, 'revision' => 1, 'basis' => 'salary', 'status' => 'draft']);

        $g = $this->gate();
        $this->assertSame(['lates_unposted'], $this->codes($g));
        $this->assertSame(1, $g['issues'][0]['count']);
    }

    public function test_employee_with_minutes_and_no_deduction_row_is_unposted_but_one_without_minutes_is_fine(): void
    {
        $a = $this->user();
        $this->dtr($a, '2026-10-05', 15);
        $b = $this->user();
        $this->dtr($b, '2026-10-05', 0);

        $g = $this->gate();
        $this->assertSame(['lates_unposted'], $this->codes($g));
        $this->assertSame(1, $g['issues'][0]['count']);
    }
}
