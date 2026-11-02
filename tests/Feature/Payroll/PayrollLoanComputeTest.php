<?php

namespace Tests\Feature\Payroll;

use App\Models\Payroll\PayrollComponent;
use App\Models\Payroll\PayrollLineAmount;
use App\Models\Payroll\PayrollPeriod;
use App\Models\Payroll\PayrollPeriodLine;
use App\Models\Payroll\PayrollSalaryBasis;
use App\Models\User;
use App\Services\Payroll\Workbench\PayrollComputeService;
use App\Services\Payroll\Workbench\PayrollLoanService;
use App\Services\Payroll\Workbench\PayrollPeriodService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PayrollLoanComputeTest extends TestCase
{
    use RefreshDatabase;

    private function period(): PayrollPeriod
    {
        return PayrollPeriod::create(['year' => 2026, 'month' => 11, 'payroll_no' => '2026-11-001', 'fund_cluster' => '01101101',
            'status' => 'draft', 'attendance_year' => 2026, 'attendance_month' => 10]);
    }

    private function person(): User
    {
        $u = User::factory()->create(['name' => 'Baguio, Louege N.', 'emp_category' => 'Plantilla Non-Teaching', 'account_type' => 'employee', 'status' => 'active']);
        PayrollSalaryBasis::create(['user_id' => $u->id, 'monthly_rate' => 24329, 'effective_from' => '2026-01-01', 'source' => 'manual']);

        return $u;
    }

    private function loan(User $u, float $amort, string $code = 'GSIS_MPL', array $extra = [])
    {
        return app(PayrollLoanService::class)->create($u, PayrollComponent::where('code', $code)->first(),
            $extra + ['lender' => 'GSIS', 'monthly_amortization' => $amort, 'start_period' => '2026-11-01'], null);
    }

    private function line(PayrollPeriod $p, User $u): PayrollPeriodLine
    {
        return PayrollPeriodLine::where('period_id', $p->id)->where('user_id', $u->id)->firstOrFail();
    }

    private function cell(PayrollPeriodLine $l, string $code): PayrollLineAmount
    {
        return PayrollLineAmount::where('line_id', $l->id)->where('component_id', PayrollComponent::where('code', $code)->value('id'))->firstOrFail();
    }

    private function compute(PayrollPeriod $p): array
    {
        return app(PayrollComputeService::class)->compute($p);
    }

    private function flags(PayrollPeriod $p, User $u): array
    {
        return array_column($this->line($p, $u)->fresh()->flags_json ?? [], 'severity', 'code');
    }

    public function test_a_scheduled_loan_becomes_a_ledger_cell_and_counts_in_the_totals(): void
    {
        $p = $this->period();
        $u = $this->person();
        $this->loan($u, 1000);
        $this->compute($p);
        $l = $this->line($p, $u);

        $this->assertSame('1000.00', $this->cell($l, 'GSIS_MPL')->amount);
        $this->assertSame('ledger', $this->cell($l, 'GSIS_MPL')->origin);
        $this->assertSame(2997.83 + 1000, (float) $l->total_deductions);
    }

    public function test_two_loans_of_one_type_are_summed_in_the_cell(): void
    {
        $p = $this->period();
        $u = $this->person();
        $this->loan($u, 1000);
        $this->loan($u, 250.50);
        $this->compute($p);

        $this->assertSame('1250.50', $this->cell($this->line($p, $u), 'GSIS_MPL')->amount);
    }

    public function test_paused_loans_and_untouched_loan_types_stay_at_zero_as_ledger_cells(): void
    {
        $p = $this->period();
        $u = $this->person();
        $loan = $this->loan($u, 1000);
        app(PayrollLoanService::class)->pause($loan, 'On leave', null);
        $this->compute($p);
        $l = $this->line($p, $u);

        $this->assertSame('0.00', $this->cell($l, 'GSIS_MPL')->amount);
        $this->assertSame('ledger', $this->cell($l, 'COOP')->origin);
    }

    public function test_a_loan_added_after_the_first_compute_shows_up_on_refresh(): void
    {
        $p = $this->period();
        $u = $this->person();
        $this->compute($p);
        $this->loan($u, 700, 'COOP', ['lender' => 'COOP']);

        $diff = app(PayrollComputeService::class)->previewDiff($p);
        $this->assertContains('COOP', array_column($diff, 'code'));
        $this->compute($p);
        $this->assertSame('700.00', $this->cell($this->line($p, $u), 'COOP')->amount);
    }

    public function test_a_hand_edit_survives_refresh_is_flagged_and_can_be_restored(): void
    {
        $p = $this->period();
        $u = $this->person();
        $this->loan($u, 1000);
        $this->compute($p);
        $svc = app(PayrollPeriodService::class);
        $comp = PayrollComponent::where('code', 'GSIS_MPL')->first();

        $svc->setAmount($this->line($p, $u), $comp, 800, '', null);
        $this->compute($p);
        $this->assertSame('800.00', $this->cell($this->line($p, $u), 'GSIS_MPL')->amount);
        $this->assertSame('manual', $this->cell($this->line($p, $u), 'GSIS_MPL')->origin);
        $this->assertSame('warn', $this->flags($p, $u)['loan_not_applied']);

        $svc->restoreLedger($this->cell($this->line($p, $u), 'GSIS_MPL'), null);
        $a = $this->cell($this->line($p, $u), 'GSIS_MPL');
        $this->assertSame('1000.00', $a->amount);
        $this->assertSame('ledger', $a->origin);
        $this->assertArrayNotHasKey('loan_not_applied', $this->flags($p, $u));
    }

    public function test_a_loan_that_ends_this_month_or_is_overdue_is_flagged(): void
    {
        $p = $this->period();
        $ends = $this->person();
        $this->loan($ends, 500, 'GSIS_MPL', ['end_period' => '2026-11-01']);
        $overdue = User::factory()->create(['name' => 'Overdue, Ola', 'emp_category' => 'Plantilla Teaching', 'account_type' => 'employee', 'status' => 'active']);
        PayrollSalaryBasis::create(['user_id' => $overdue->id, 'monthly_rate' => 20000, 'effective_from' => '2026-01-01', 'source' => 'manual']);
        $this->loan($overdue, 500, 'COOP', ['lender' => 'COOP', 'start_period' => '2026-01-01', 'end_period' => '2026-09-01']);

        $this->compute($p);

        $this->assertSame('info', $this->flags($p, $ends)['loan_ending']);
        $this->assertSame('warn', $this->flags($p, $overdue)['loan_ending']);
    }
}
