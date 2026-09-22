<?php

namespace Tests\Feature\HR;

use App\Models\Payroll\PayrollBatch;
use App\Models\Payroll\PayrollItem;
use App\Models\SalaryGrade;
use App\Models\User;
use App\Services\HR\EmployeeMonthlySalaryResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LeaveTardinessSalaryTest extends TestCase
{
    use RefreshDatabase;

    private function resolver(): EmployeeMonthlySalaryResolver
    {
        return app(EmployeeMonthlySalaryResolver::class);
    }

    private function employee(array $attrs = []): User
    {
        return User::factory()->create($attrs + ['emp_category' => 'Plantilla Non-Teaching', 'account_type' => 'employee']);
    }

    private function payrollItem(User $user, int $year, int $month, float $basic): PayrollItem
    {
        $batch = PayrollBatch::create([
            'payroll_no'   => 'T-'.uniqid(),
            'disbursement_type' => ['monthly_salary'],
            'period_start' => sprintf('%04d-%02d-01', $year, $month),
            'period_end'   => sprintf('%04d-%02d-28', $year, $month),
            'month'        => $month,
            'year'         => $year,
            'uploaded_by'  => User::factory()->create()->id,
        ]);

        return PayrollItem::create([
            'batch_id' => $batch->id, 'month' => $month, 'year' => $year,
            'matched_user_id' => $user->id, 'basic_salary' => $basic,
        ]);
    }

    public function test_uses_latest_payroll_upload_at_or_before_the_month(): void
    {
        $user = $this->employee();
        $this->payrollItem($user, 2026, 6, 28000);
        $this->payrollItem($user, 2026, 7, 30000);

        $aug = $this->resolver()->resolve($user, 2026, 8);
        $this->assertSame(30000.0, $aug['amount']);
        $this->assertSame('payroll_upload', $aug['source']);
        $this->assertSame('2026-07', $aug['ref']);

        $this->assertSame(28000.0, $this->resolver()->resolve($user, 2026, 6)['amount']);
    }

    public function test_ignores_payroll_months_after_the_deduction_month(): void
    {
        $user = $this->employee();
        $this->payrollItem($user, 2026, 7, 30000);

        $this->assertNull($this->resolver()->resolve($user, 2026, 6));
    }

    public function test_ignores_payroll_items_without_a_basic_salary(): void
    {
        // payroll_items.basic_salary is NOT NULL — "no salary" is stored as 0 (e.g. a bonus-only row).
        $user = $this->employee();
        $this->payrollItem($user, 2026, 6, 0);
        $this->payrollItem($user, 2026, 7, 0);

        $this->assertNull($this->resolver()->resolve($user, 2026, 8));
    }

    public function test_falls_back_to_current_salary_grades_tranche_for_grade_and_step(): void
    {
        SalaryGrade::create(['grade' => 11, 'step' => 1, 'monthly_rate' => 21349, 'tranche' => 'SSL V T4 2023', 'effective_date' => '2023-01-01', 'is_current' => false]);
        SalaryGrade::create(['grade' => 11, 'step' => 1, 'monthly_rate' => 31705, 'tranche' => 'SSL VI T3 2026', 'effective_date' => '2026-01-01', 'is_current' => true]);
        $user = $this->employee(['salary_grade' => 11, 'salary_step' => 1]);

        $resolved = $this->resolver()->resolve($user, 2026, 9);

        $this->assertSame(31705.0, $resolved['amount']);
        $this->assertSame('salary_grade', $resolved['source']);
        $this->assertSame('SG11-1', $resolved['ref']);
    }

    public function test_payroll_upload_wins_over_salary_grade(): void
    {
        SalaryGrade::create(['grade' => 11, 'step' => 1, 'monthly_rate' => 31705, 'tranche' => 'SSL VI T3 2026', 'effective_date' => '2026-01-01', 'is_current' => true]);
        $user = $this->employee(['salary_grade' => 11, 'salary_step' => 1]);
        $this->payrollItem($user, 2026, 7, 30000);

        $this->assertSame('payroll_upload', $this->resolver()->resolve($user, 2026, 9)['source']);
    }

    public function test_returns_null_when_no_source_has_a_salary(): void
    {
        $this->assertNull($this->resolver()->resolve($this->employee(), 2026, 9));
        $this->assertNull($this->resolver()->resolve($this->employee(['salary_grade' => 11]), 2026, 9)); // no step, no rate row
    }
}
