<?php

namespace Tests\Feature\Reports\Definitions;

use App\Models\Division;
use App\Models\Payroll\PayrollBatch;
use App\Models\Payroll\PayrollItem;
use App\Models\User;
use App\Services\Reports\Definitions\Payroll\DeductionsSummaryReport;
use App\Services\Reports\Definitions\Payroll\PayrollCostByDivisionReport;
use App\Services\Reports\ReportDefinition;
use App\Services\Reports\ReportResult;
use App\Services\Reports\ReportRunner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesReportViewers;
use Tests\TestCase;

class PayrollReportsTest extends TestCase
{
    use CreatesReportViewers, RefreshDatabase;

    private function runReport(ReportDefinition $definition, array $input = [], ?User $viewer = null): ReportResult
    {
        $viewer ??= $this->viewerWith(['reports.payroll', 'reports.all-divisions']);
        $runner = app(ReportRunner::class);

        return $runner->run($definition, $runner->filtersFor($definition, $input), $viewer);
    }

    private function batch(int $year, int $month): PayrollBatch
    {
        $uploader = User::factory()->create(['account_type' => 'report_viewer']);

        return PayrollBatch::create([
            'payroll_no' => 'PR-'.$year.'-'.$month.'-'.uniqid(), 'disbursement_type' => ['payroll'],
            'period_start' => sprintf('%d-%02d-01', $year, $month), 'period_end' => sprintf('%d-%02d-28', $year, $month),
            'month' => $month, 'year' => $year, 'uploaded_by' => $uploader->id,
        ]);
    }

    private function item(PayrollBatch $b, ?User $u, array $amounts, string $raw = 'Someone', ?string $officeDivision = null): PayrollItem
    {
        return PayrollItem::create(array_merge([
            'batch_id' => $b->id, 'month' => $b->month, 'year' => $b->year,
            'matched_user_id' => $u?->id, 'employee_name_raw' => $raw, 'office_division' => $officeDivision,
        ], $amounts));
    }

    public function test_cost_by_division_totals_per_division_with_unmatched_bucket(): void
    {
        $cid = Division::create(['division_name' => 'Curriculum and Instruction', 'acronym' => 'CID', 'status' => 'active']);
        $fad = Division::create(['division_name' => 'Finance and Administrative', 'acronym' => 'FAD', 'status' => 'active']);
        $a = $this->employee(['division_id' => $cid->id]);
        $b = $this->employee(['division_id' => $fad->id]);
        $batch = $this->batch(2026, 3);
        $this->item($batch, $a, ['gross_earnings' => 50000, 'total_deductions' => 10000, 'net_pay' => 40000], 'A');
        $this->item($batch, $b, ['gross_earnings' => 30000, 'total_deductions' => 5000, 'net_pay' => 25000], 'B');
        $this->item($batch, null, ['gross_earnings' => 20000, 'total_deductions' => 2000, 'net_pay' => 18000], 'C', 'Cashier Office');
        $this->item($this->batch(2026, 4), $a, ['gross_earnings' => 99999, 'total_deductions' => 0, 'net_pay' => 99999], 'A');

        $result = $this->runReport(app(PayrollCostByDivisionReport::class), ['year' => 2026, 'month' => 3]);
        $byDivision = $result->rows->keyBy('division');

        $this->assertEquals(50000, $byDivision['Curriculum and Instruction']['gross']);
        $this->assertEquals(25000, $byDivision['Finance and Administrative']['net']);
        $this->assertEquals(20000, $byDivision['Cashier Office']['gross']);
        $this->assertEquals(100000, $result->summary[0]['value']);
        $this->assertEquals(17000, $result->summary[1]['value']);
    }

    public function test_cost_report_without_all_divisions_only_shows_own_division(): void
    {
        $cid = Division::create(['division_name' => 'CID', 'acronym' => 'CID', 'status' => 'active']);
        $fad = Division::create(['division_name' => 'FAD', 'acronym' => 'FAD', 'status' => 'active']);
        $viewer = $this->viewerWith(['reports.payroll'], ['division_id' => $cid->id]);
        $batch = $this->batch(2026, 3);
        $this->item($batch, $this->employee(['division_id' => $cid->id]), ['gross_earnings' => 1000, 'total_deductions' => 0, 'net_pay' => 1000]);
        $this->item($batch, $this->employee(['division_id' => $fad->id]), ['gross_earnings' => 9000, 'total_deductions' => 0, 'net_pay' => 9000]);
        $this->item($batch, null, ['gross_earnings' => 5000, 'total_deductions' => 0, 'net_pay' => 5000], 'Unmatched');

        $rows = $this->runReport(app(PayrollCostByDivisionReport::class), ['year' => 2026, 'month' => 3], $viewer)->rows;

        $this->assertSame(['CID'], $rows->pluck('division')->all());
    }

    public function test_deductions_summary_sums_each_deduction_type(): void
    {
        $u1 = $this->employee();
        $u2 = $this->employee();
        $batch = $this->batch(2026, 3);
        $this->item($batch, $u1, ['gross_earnings' => 1, 'total_deductions' => 0, 'net_pay' => 0, 'gsis_contribution' => 1800, 'bir_tax' => 2500, 'philhealth_contribution' => 0]);
        $this->item($batch, $u2, ['gross_earnings' => 1, 'total_deductions' => 0, 'net_pay' => 0, 'gsis_contribution' => 1200, 'credit_union' => 500]);

        $result = $this->runReport(app(DeductionsSummaryReport::class), ['year' => 2026, 'month' => 3]);
        $by = $result->rows->keyBy('deduction');

        $this->assertEquals(3000, $by['GSIS Contribution']['total']);
        $this->assertEquals(2, $by['GSIS Contribution']['employees']);
        $this->assertEquals(2500, $by['Withholding Tax']['total']);
        $this->assertEquals(500, $by['Cooperative (Credit Union)']['total']);
        $this->assertFalse($by->has('PhilHealth Contribution'), 'zero-total deductions are omitted');
        $this->assertSame('GSIS Contribution', $result->rows->first()['deduction'], 'largest first');
        $this->assertEquals(6000, $result->summary[0]['value']);
    }

    public function test_payroll_reports_are_empty_with_no_payroll_data(): void
    {
        $this->assertCount(0, $this->runReport(app(PayrollCostByDivisionReport::class))->rows);
        $this->assertCount(0, $this->runReport(app(DeductionsSummaryReport::class))->rows);
    }

    public function test_deductions_summary_includes_every_deduction_column_that_feeds_total_deductions(): void
    {
        $u = $this->employee();
        $batch = $this->batch(2026, 4);
        $this->item($batch, $u, [
            'gross_earnings' => 1, 'total_deductions' => 0, 'net_pay' => 0,
            'wht_hazard' => 100, 'wht_cna' => 200, 'longevity_tax' => 300, 'philhealth_differential' => 400,
            'hdmf_additional' => 500, 'pvp_overpayment' => 600, 'ob_travel_seminar' => 700,
        ]);

        $result = $this->runReport(app(DeductionsSummaryReport::class), ['year' => 2026, 'month' => 4]);

        $this->assertEquals(2800, $result->summary[0]['value']);
        $this->assertCount(7, $result->rows);
    }
}
