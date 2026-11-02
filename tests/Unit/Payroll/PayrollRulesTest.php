<?php

namespace Tests\Unit\Payroll;

use App\Services\Payroll\Workbench\PayrollRules;
use Carbon\Carbon;
use Tests\TestCase;

class PayrollRulesTest extends TestCase
{
    public function test_gsis_rlip_is_nine_percent_of_basic(): void
    {
        $this->assertSame(2189.61, PayrollRules::gsisRlip(24329));
        $this->assertSame(3488.76, PayrollRules::gsisRlip(38764));
    }

    public function test_phic_is_two_and_a_half_percent_rounded_half_down(): void
    {
        $this->assertSame(608.22, PayrollRules::phicEmployee(24329));
        $this->assertSame(969.10, PayrollRules::phicEmployee(38764));
        $this->assertSame(2044.90, PayrollRules::phicEmployee(81796));
    }

    public function test_phic_respects_floor_and_ceiling(): void
    {
        $this->assertSame(250.00, PayrollRules::phicEmployee(5000));
        $this->assertSame(2500.00, PayrollRules::phicEmployee(150000));
    }

    public function test_pera_cut_is_lwop_days_times_pera_over_22(): void
    {
        $this->assertSame(0.0, PayrollRules::peraCut(0));
        $this->assertSame(90.91, PayrollRules::peraCut(1));
        $this->assertSame(2000.00, PayrollRules::peraCut(22));
    }

    public function test_halves_split_net_and_second_half_takes_the_remainder(): void
    {
        $this->assertSame(['first' => 500.01, 'second' => 500.00], PayrollRules::halves(1000.01));
        $neg = PayrollRules::halves(-101.01);
        $this->assertSame(-101.01, round($neg['first'] + $neg['second'], 2));
    }

    public function test_prorate_scales_by_working_days(): void
    {
        $this->assertSame(15000.00, PayrollRules::prorate(30000, 11, 22));
    }

    public function test_working_days_counts_monday_to_friday_only(): void
    {
        $this->assertSame(21, PayrollRules::workingDays(Carbon::parse('2026-11-01'), Carbon::parse('2026-11-30')));
        $this->assertSame(0, PayrollRules::workingDays(Carbon::parse('2026-11-07'), Carbon::parse('2026-11-07')));
    }

    public function test_bir_hint_uses_taxable_income_after_mandatory_contributions(): void
    {
        // taxable = 60000 - 0 - 5400 - 1500 - 200 = 52900 -> 2500 + (52900-33332)*0.25 = 7392.00
        $this->assertSame(7392.00, PayrollRules::birHint(60000, 0, 5400, 1500, 200));
        $this->assertSame(0.0, PayrollRules::birHint(22000, 0, 1800, 500, 200));
    }
}
