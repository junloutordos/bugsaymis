<?php

namespace Tests\Feature\Payroll;

use App\Models\HR\EmployeeProfile;
use App\Models\HR\LeaveTardinessDeduction;
use App\Models\Payroll\PayrollComponent;
use App\Models\Payroll\PayrollLineAmount;
use App\Models\Payroll\PayrollPeriod;
use App\Models\Payroll\PayrollPeriodLine;
use App\Models\Payroll\PayrollSalaryBasis;
use App\Models\User;
use App\Services\Payroll\Workbench\PayrollComputeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PayrollComputeTest extends TestCase
{
    use RefreshDatabase;

    private function period(): PayrollPeriod
    {
        return PayrollPeriod::create(['year' => 2026, 'month' => 11, 'payroll_no' => '2026-11-001', 'fund_cluster' => '01101101',
            'status' => 'draft', 'attendance_year' => 2026, 'attendance_month' => 10]);
    }

    private function person(string $name, float $rate, string $cat = 'Plantilla Non-Teaching'): User
    {
        $u = User::factory()->create(['name' => $name, 'emp_category' => $cat, 'account_type' => 'employee', 'status' => 'active', 'position' => 'SST I']);
        PayrollSalaryBasis::create(['user_id' => $u->id, 'monthly_rate' => $rate, 'effective_from' => '2026-01-01', 'source' => 'manual']);

        return $u;
    }

    private function compute(PayrollPeriod $p): array
    {
        return app(PayrollComputeService::class)->compute($p);
    }

    private function line(PayrollPeriod $p, User $u): PayrollPeriodLine
    {
        return PayrollPeriodLine::where('period_id', $p->id)->where('user_id', $u->id)->firstOrFail();
    }

    private function amt(PayrollPeriodLine $l, string $code): PayrollLineAmount
    {
        return PayrollLineAmount::where('line_id', $l->id)->where('component_id', PayrollComponent::where('code', $code)->value('id'))->firstOrFail();
    }

    private function val(PayrollPeriodLine $l, string $code): float
    {
        return (float) $this->amt($l, $code)->amount;
    }

    public function test_sheet_rules_for_a_non_teaching_employee_without_lates(): void
    {
        $p = $this->period();
        $u = $this->person('Baguio, Louege N.', 24329);

        $r = $this->compute($p);
        $l = $this->line($p, $u);

        $this->assertSame(1, $r['created']);
        $this->assertSame(26329.0, (float) $l->gross);
        $this->assertSame(2189.61, $this->val($l, 'GSIS_RLIP'));
        $this->assertSame(608.22, $this->val($l, 'PHIC'));
        $this->assertSame(200.0, $this->val($l, 'PAGIBIG_EE'));
        $this->assertSame(2997.83, (float) $l->total_deductions);
        $this->assertSame(23331.17, (float) $l->net);
        $this->assertSame(11665.59, (float) $l->first_half);
        $this->assertSame(11665.58, (float) $l->second_half);
        $this->assertSame('STAFF', $l->section);
        $this->assertSame('salary_basis', $l->salary_source);
        $this->assertSame('computed', $p->fresh()->status);
    }

    public function test_teaching_employee_with_posted_lwop_gets_a_pera_cut_and_the_posted_amount(): void
    {
        $p = $this->period();
        $u = $this->person('Yamit, Marian Mae M.', 81796, 'Plantilla Teaching');
        LeaveTardinessDeduction::create(['user_id' => $u->id, 'year' => 2026, 'month' => 10, 'revision' => 1, 'basis' => 'salary',
            'status' => 'posted', 'lwop_days' => 0.083, 'salary_deduction_amount' => 308.59]);

        $this->compute($p);
        $l = $this->line($p, $u);

        $this->assertSame('FACULTY', $l->section);
        $this->assertSame(1992.45, (float) $l->pera);                    // 2000 - 0.083*2000/22
        $this->assertSame(308.59, $this->val($l, 'TARDINESS_LAWOP'));
        $this->assertSame('feed', $this->amt($l, 'TARDINESS_LAWOP')->origin);
        $this->assertSame(73873.32, (float) $l->net);
    }

    public function test_track_a_minutes_charged_to_vacation_leave_do_not_cut_pera(): void
    {
        $p = $this->period();
        $u = $this->person('Abad, Ana', 30000);
        LeaveTardinessDeduction::create(['user_id' => $u->id, 'year' => 2026, 'month' => 10, 'revision' => 1, 'basis' => 'leave_credit',
            'status' => 'posted', 'lwop_days' => 0, 'salary_deduction_amount' => 0]);

        $this->compute($p);
        $this->assertSame(2000.0, (float) $this->line($p, $u)->pera);
    }

    public function test_refresh_keeps_manual_and_override_cells_and_updates_auto_ones(): void
    {
        $p = $this->period();
        $u = $this->person('Baguio, Louege N.', 24329);
        $this->compute($p);
        $l = $this->line($p, $u);

        $this->amt($l, 'BIR')->update(['amount' => 3060.73, 'origin' => 'manual']);
        $this->amt($l, 'GSIS_RLIP')->update(['amount' => 9999, 'origin' => 'override', 'auto_value' => 2189.61]);
        PayrollSalaryBasis::create(['user_id' => $u->id, 'monthly_rate' => 30000, 'effective_from' => '2026-11-01', 'source' => 'manual']);

        $this->compute($p);
        $l = $this->line($p, $u);

        $this->assertSame(3060.73, $this->val($l, 'BIR'));
        $this->assertSame('manual', $this->amt($l, 'BIR')->origin);
        $this->assertSame(9999.0, $this->val($l, 'GSIS_RLIP'));
        $this->assertSame(2700.0, (float) $this->amt($l, 'GSIS_RLIP')->auto_value);
        $this->assertSame(750.0, $this->val($l, 'PHIC'));
        $this->assertSame(32000.0, (float) $l->gross);
        $this->assertSame(9999 + 3060.73 + 750 + 200, (float) $l->total_deductions);
    }

    public function test_employee_without_a_salary_source_gets_a_zero_row_without_error(): void
    {
        $p = $this->period();
        $u = User::factory()->create(['name' => 'Nosalary, Nina', 'emp_category' => 'Plantilla Teaching', 'account_type' => 'employee', 'status' => 'active']);

        $this->compute($p);
        $l = $this->line($p, $u);

        $this->assertSame(0.0, (float) $l->basic);
        $this->assertNull($l->salary_source);
        $this->assertSame(0.0, (float) $l->total_deductions);
        $this->assertSame(0.0, (float) $l->net);
    }

    public function test_deductions_above_gross_give_a_negative_net_whose_halves_add_up(): void
    {
        $p = $this->period();
        $u = $this->person('Low, Lou', 10000);
        $this->compute($p);
        $this->amt($this->line($p, $u), 'BIR')->update(['amount' => 50000, 'origin' => 'manual']);

        $this->compute($p);
        $l = $this->line($p, $u);

        $this->assertSame(-39350.0, (float) $l->net);
        $this->assertSame(-39350.0, round((float) $l->first_half + (float) $l->second_half, 2));
    }

    public function test_mid_month_hire_is_prorated_by_working_days(): void
    {
        $p = $this->period();
        $u = $this->person('Mid, Max', 21000);
        (new EmployeeProfile())->forceFill(['user_id' => $u->id, 'employment_type' => 'permanent', 'appointment_date' => '2026-11-17'])->save();

        $this->compute($p);
        $l = $this->line($p, $u);

        $this->assertSame(10, $l->days_employed);
        $this->assertSame(21, $l->days_in_month);
        $this->assertSame(10000.0, (float) $l->basic);
        $this->assertSame(952.38, (float) $l->pera);
    }

    public function test_a_line_that_leaves_the_roster_is_removed_unless_it_carries_hand_entries(): void
    {
        $p = $this->period();
        $plain = $this->person('Plain, Pat', 20000);
        $edited = $this->person('Edited, Ed', 20000);
        $this->compute($p);
        $this->amt($this->line($p, $edited), 'BIR')->update(['amount' => 500, 'origin' => 'manual']);

        $plain->update(['status' => 'inactive']);
        $edited->update(['status' => 'inactive']);
        $r = $this->compute($p);

        $this->assertSame(1, $r['removed']);
        $this->assertSame(0, PayrollPeriodLine::where('user_id', $plain->id)->count());
        $this->assertSame(1, PayrollPeriodLine::where('user_id', $edited->id)->count());
    }

    public function test_preview_diff_reports_changes_without_writing_them(): void
    {
        $p = $this->period();
        $u = $this->person('Baguio, Louege N.', 24329);
        $this->compute($p);
        PayrollSalaryBasis::create(['user_id' => $u->id, 'monthly_rate' => 30000, 'effective_from' => '2026-11-01', 'source' => 'manual']);

        $diff = app(PayrollComputeService::class)->previewDiff($p);

        $this->assertContains('PHIC', array_column($diff, 'code'));
        $this->assertSame(608.22, $this->val($this->line($p, $u), 'PHIC'));       // nothing written
    }
}
