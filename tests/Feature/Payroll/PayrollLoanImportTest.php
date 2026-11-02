<?php

namespace Tests\Feature\Payroll;

use App\Models\Payroll\PayrollBatch;
use App\Models\Payroll\PayrollComponent;
use App\Models\Payroll\PayrollItem;
use App\Models\Payroll\PayrollLoan;
use App\Models\User;
use App\Services\Payroll\Workbench\PayrollLoanService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PayrollLoanImportTest extends TestCase
{
    use RefreshDatabase;

    private function item(?User $u, array $cols, int $year = 2026, int $month = 10): PayrollItem
    {
        $batch = PayrollBatch::create(['payroll_no' => 'T-'.uniqid(), 'disbursement_type' => ['monthly_salary'], 'period_start' => "$year-$month-01", 'period_end' => "$year-$month-28",
            'month' => $month, 'year' => $year, 'uploaded_by' => User::factory()->create()->id]);

        return PayrollItem::create($cols + ['batch_id' => $batch->id, 'month' => $month, 'year' => $year, 'matched_user_id' => $u?->id, 'basic_salary' => 20000]);
    }

    private function svc(): PayrollLoanService
    {
        return app(PayrollLoanService::class);
    }

    public function test_dry_run_reports_and_writes_nothing_then_apply_creates_one_loan_per_nonzero_loan_column(): void
    {
        $u = User::factory()->create(['emp_category' => 'Plantilla Teaching']);
        $this->item($u, ['gsis_gfal' => 9634.44, 'hdmf_mp2' => 500, 'credit_union' => 2297.9, 'landbank_loan' => 0, 'bir_tax' => 3060.73, 'gsis_contribution' => 1800]);

        $dry = $this->svc()->importFromPayrollItems(2026, 10, false, null);
        $this->assertSame(3, $dry['would_create']);
        $this->assertSame(0, PayrollLoan::count());

        $r = $this->svc()->importFromPayrollItems(2026, 10, true, null);
        $this->assertSame(3, $r['created']);
        $byType = PayrollLoan::with('component')->get()->mapWithKeys(fn ($l) => [$l->component->code => $l]);
        $this->assertSame('GSIS', $byType['GSIS_GFAL']->lender);
        $this->assertSame('PAGIBIG', $byType['HDMF_MP2']->lender);
        $this->assertSame('COOP', $byType['COOP']->lender);
        $this->assertSame('9634.44', $byType['GSIS_GFAL']->monthly_amortization);
        $this->assertNull($byType['GSIS_GFAL']->balance);
        $this->assertSame('2026-10-01', $byType['GSIS_GFAL']->start_period->toDateString());
        $this->assertStringContainsString('2026-10', $byType['GSIS_GFAL']->notes);
    }

    public function test_a_second_run_creates_nothing(): void
    {
        $u = User::factory()->create();
        $this->item($u, ['gsis_gfal' => 100]);

        $this->svc()->importFromPayrollItems(2026, 10, true, null);
        $again = $this->svc()->importFromPayrollItems(2026, 10, true, null);

        $this->assertSame(0, $again['created']);
        $this->assertSame(1, $again['skipped']);
        $this->assertSame(1, PayrollLoan::count());
    }

    public function test_unmatched_items_and_other_months_are_ignored(): void
    {
        $this->item(null, ['gsis_gfal' => 100]);
        $u = User::factory()->create();
        $this->item($u, ['gsis_gfal' => 100], 2026, 9);

        $this->assertSame(0, $this->svc()->importFromPayrollItems(2026, 10, true, null)['created']);
    }

    public function test_the_command_is_a_dry_run_unless_apply_is_given(): void
    {
        $u = User::factory()->create();
        $this->item($u, ['gsis_gfal' => 100]);

        $this->artisan('payroll:import-loans', ['year' => 2026, 'month' => 10])->assertExitCode(0);
        $this->assertSame(0, PayrollLoan::count());
        $this->artisan('payroll:import-loans', ['year' => 2026, 'month' => 10, '--apply' => true])->assertExitCode(0);
        $this->assertSame(1, PayrollLoan::count());
    }
}
