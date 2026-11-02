<?php

namespace Tests\Feature\Payroll;

use App\Exports\PayrollFormExport;
use App\Exports\PayrollRemittanceExport;
use App\Models\HR\EmployeeProfile;
use App\Models\Payroll\PayrollComponent;
use App\Models\Payroll\PayrollLineAmount;
use App\Models\Payroll\PayrollPeriod;
use App\Models\Payroll\PayrollPeriodLine;
use App\Models\Payroll\PayrollSalaryBasis;
use App\Models\User;
use App\Services\Payroll\Workbench\PayrollComputeService;
use App\Services\Payroll\Workbench\PayrollRemittanceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PayrollRemittanceTest extends TestCase
{
    use RefreshDatabase;

    private function svc(): PayrollRemittanceService
    {
        return app(PayrollRemittanceService::class);
    }

    private function period(): PayrollPeriod
    {
        $a = User::factory()->create(['name' => 'Abar, Emmalou C.', 'emp_category' => 'Plantilla Non-Teaching', 'account_type' => 'employee', 'status' => 'active', 'position' => 'AO III']);
        $b = User::factory()->create(['name' => 'Yamit, Marian Mae M.', 'emp_category' => 'Plantilla Teaching', 'account_type' => 'employee', 'status' => 'active', 'position' => 'SST IV']);
        foreach ([[$a, 38764], [$b, 81796]] as [$u, $rate]) {
            PayrollSalaryBasis::create(['user_id' => $u->id, 'monthly_rate' => $rate, 'effective_from' => '2026-01-01', 'source' => 'manual']);
        }
        (new EmployeeProfile())->forceFill(['user_id' => $a->id, 'employment_type' => 'permanent', 'gsis_bp_no' => '1234567', 'pagibig_mid_no' => '1212-3434-5656', 'philhealth_no' => '11-222333444-5', 'tin_no' => '123-456-789'])->save();

        $p = PayrollPeriod::create(['year' => 2026, 'month' => 11, 'payroll_no' => '2026-11-001', 'fund_cluster' => '01101101', 'status' => 'draft', 'attendance_year' => 2026, 'attendance_month' => 10]);
        app(PayrollComputeService::class)->compute($p);
        $set = function (User $u, string $code, float $amt) use ($p) {
            $line = PayrollPeriodLine::where('period_id', $p->id)->where('user_id', $u->id)->first();
            PayrollLineAmount::where('line_id', $line->id)->where('component_id', PayrollComponent::where('code', $code)->value('id'))->update(['amount' => $amt, 'origin' => 'manual']);
        };
        $set($a, 'GSIS_GFAL', 9634.44);
        $set($a, 'HDMF_MP2', 500);
        $set($a, 'BIR', 3060.73);
        $set($a, 'COOP', 2297.90);
        $set($b, 'LANDBANK', 7891.88);
        $set($b, 'GSIS_MPL', 4992.99);
        $set($b, 'BIR', 13036.63);

        return $p->fresh();
    }

    public function test_each_agency_total_is_the_sum_of_its_components(): void
    {
        $p = $this->period();

        $gsis = $this->svc()->schedule($p, 'gsis');
        $this->assertSame(round(38764 * 0.09 + 9634.44 + 81796 * 0.09 + 4992.99, 2), $gsis['total']);

        $this->assertSame(round(200 * 2 + 500, 2), $this->svc()->schedule($p, 'pagibig')['total']);
        $this->assertSame(round(969.10 + 2044.90, 2), $this->svc()->schedule($p, 'phic')['total']);
        $this->assertSame(round(3060.73 + 13036.63, 2), $this->svc()->schedule($p, 'bir')['total']);
        $this->assertSame(2297.90, $this->svc()->schedule($p, 'coop')['total']);
        $this->assertSame(7891.88, $this->svc()->schedule($p, 'landbank')['total']);
    }

    public function test_zero_rows_are_dropped_and_the_matching_id_is_shown(): void
    {
        $p = $this->period();

        $coop = $this->svc()->schedule($p, 'coop');
        $this->assertCount(1, $coop['rows']);
        $this->assertSame('Abar, Emmalou C.', $coop['rows'][0]['name']);

        $gsis = $this->svc()->schedule($p, 'gsis');
        $abar = collect($gsis['rows'])->firstWhere('name', 'Abar, Emmalou C.');
        $this->assertSame('1234567', $abar['ids']['GSIS BP No.']);
        $this->assertSame('1212-3434-5656', $this->svc()->schedule($p, 'pagibig')['rows'][0]['ids']['Pag-IBIG MID No.']);
        $this->assertSame('123-456-789', $this->svc()->schedule($p, 'bir')['rows'][0]['ids']['TIN']);
    }

    public function test_staff_come_before_faculty_and_an_unknown_agency_is_refused(): void
    {
        $p = $this->period();
        $names = array_column($this->svc()->schedule($p, 'bir')['rows'], 'name');
        $this->assertSame(['Abar, Emmalou C.', 'Yamit, Marian Mae M.'], $names);

        $this->expectException(\InvalidArgumentException::class);
        $this->svc()->schedule($p, 'sss');
    }

    public function test_the_remittance_export_has_a_header_and_the_same_grand_total(): void
    {
        $p = $this->period();
        $schedule = $this->svc()->schedule($p, 'gsis');
        $rows = (new PayrollRemittanceExport($schedule, $p))->array();

        $flat = json_encode($rows);
        $this->assertStringContainsString('GSIS', $flat);
        $this->assertStringContainsString('Abar, Emmalou C.', $flat);
        $this->assertSame($schedule['total'], (float) end($rows)[count(end($rows)) - 1]);
    }

    public function test_the_form_export_lists_every_employee_and_the_grand_total(): void
    {
        $p = $this->period();
        $rows = (new PayrollFormExport($p))->array();
        $flat = json_encode($rows);

        foreach (['PAYROLL', 'Abar, Emmalou C.', 'Yamit, Marian Mae M.', 'GRAND TOTAL', 'Salaries and Wages-Regular', 'Net Amount Due', '2026-11-001'] as $needle) {
            $this->assertStringContainsString($needle, $flat, $needle);
        }
        $this->assertStringContainsString(number_format((float) $p->lines()->sum('net'), 2, '.', ''), str_replace(',', '', $flat));
    }
}
