<?php

namespace Tests\Feature\Payroll;

use App\Models\Payroll\PayrollComponent;
use App\Models\Payroll\PayrollLineAmount;
use App\Models\Payroll\PayrollNameAlias;
use App\Models\Payroll\PayrollPeriod;
use App\Models\Payroll\PayrollPeriodLine;
use App\Models\User;
use App\Services\Payroll\Workbench\PayrollSheetParser;
use App\Services\Payroll\Workbench\PayrollVarianceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\PayrollWorkbookFactory;
use Tests\TestCase;

class PayrollVarianceTest extends TestCase
{
    use RefreshDatabase;

    private string $file;

    /** @var array<string,User> */
    private array $users = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->file = sys_get_temp_dir().'/payroll-variance-'.uniqid().'.xlsx';
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
        parent::tearDown();
    }

    private function svc(): PayrollVarianceService
    {
        return app(PayrollVarianceService::class);
    }

    /** Excel with two employees; returns [period built to match it exactly, parsed sheet]. */
    private function matched(array $sheetOver = [], array $userNames = []): array
    {
        $names = $userNames + ['ABAR, Emmalou C.' => 'ABAR, Emmalou C.', 'YAMIT, Marian Mae M.' => 'YAMIT, Marian Mae M.'];
        foreach ($names as $sheetName => $dbName) {
            $this->users[$sheetName] = User::factory()->create(['name' => $dbName, 'emp_category' => 'Plantilla Teaching', 'account_type' => 'employee', 'status' => 'active']);
        }
        $rows = [
            ['name' => 'ABAR, Emmalou C.', 'position' => 'AO III', 'section' => 'STAFF', 'basic' => 38764, 'pera' => 2000, 'bir' => 3060.73, 'phic' => 969.1, 'pagibig_ee' => 200, 'loans' => ['gsis:GFAL' => 9634.44]],
            ['name' => 'YAMIT, Marian Mae M.', 'position' => 'SST IV', 'section' => 'FACULTY', 'basic' => 81796, 'pera' => 2000, 'bir' => 13036.63, 'phic' => 2044.9, 'pagibig_ee' => 200],
        ];
        if (isset($sheetOver['error_in'])) {
            $rows[0]['error_in'] = $sheetOver['error_in'];
        }
        PayrollWorkbookFactory::make($this->file, [['title' => 'NOVEMBER', 'payroll_no' => '2026-11-001', 'period' => 'NOVEMBER 1-30, 2026', 'layout' => 'oct', 'rows' => $rows]]);
        $parsed = app(PayrollSheetParser::class)->parse($this->file, 'NOVEMBER');

        $p = PayrollPeriod::create(['year' => 2026, 'month' => 11, 'payroll_no' => '2026-11-001', 'fund_cluster' => '01101101', 'status' => 'computed', 'attendance_year' => 2026, 'attendance_month' => 10]);
        $codes = PayrollComponent::pluck('id', 'code');
        foreach ($parsed['rows'] as $r) {
            $line = $p->lines()->create(['user_id' => $this->users[$r['name']]->id, 'serial' => $r['serial'], 'section' => $r['section'], 'name' => $r['name'], 'basic' => $r['amounts']['BASIC'],
                'pera' => $r['amounts']['PERA'], 'gross' => $r['gross'], 'total_deductions' => $r['total_deductions'], 'net' => $r['net'], 'first_half' => $r['first_half'], 'second_half' => $r['second_half']]);
            foreach ($r['amounts'] as $code => $amt) {
                if (isset($codes[$code])) {
                    $line->amounts()->create(['component_id' => $codes[$code], 'amount' => $amt, 'origin' => 'auto']);
                }
            }
        }

        return [$p->fresh(), $parsed];
    }

    private function bump(PayrollPeriod $p, string $name, string $code, float $by): void
    {
        $line = PayrollPeriodLine::where('period_id', $p->id)->where('name', $name)->first();
        $a = PayrollLineAmount::where('line_id', $line->id)->where('component_id', PayrollComponent::where('code', $code)->value('id'))->first();
        $a->update(['amount' => (float) $a->amount + $by]);
    }

    private function kinds(array $r): array
    {
        return array_column($r['details'], 'kind');
    }

    public function test_identical_numbers_produce_no_differences(): void
    {
        [$p, $parsed] = $this->matched();
        $r = $this->svc()->compare($p, $parsed);

        $this->assertSame([], $r['details']);
        $this->assertSame(2, $r['summary']['matched']);
        $this->assertSame(0, $r['summary']['real']);
        $this->assertSame(0.0, $r['summary']['totals']['diff']['net']);
    }

    public function test_up_to_five_centavos_is_rounding_and_more_is_real(): void
    {
        [$p, $parsed] = $this->matched();
        $this->bump($p, 'ABAR, Emmalou C.', 'BIR', 0.05);
        $this->bump($p, 'ABAR, Emmalou C.', 'PHIC', 0.01);
        $this->bump($p, 'YAMIT, Marian Mae M.', 'PHIC', 0.06);

        $r = $this->svc()->compare($p, $parsed);

        $byKey = collect($r['details'])->keyBy(fn ($d) => $d['name'].'|'.$d['component']);
        $this->assertSame('rounding', $byKey['ABAR, Emmalou C.|BIR']['kind']);
        $this->assertSame('rounding', $byKey['ABAR, Emmalou C.|PHIC']['kind']);
        $this->assertSame('real', $byKey['YAMIT, Marian Mae M.|PHIC']['kind']);
        $this->assertSame(2, $r['summary']['rounding']);
        $this->assertSame(1, $r['summary']['real']);
        $this->assertSame(2044.9, $byKey['YAMIT, Marian Mae M.|PHIC']['excel']);
        $this->assertSame(2044.96, $byKey['YAMIT, Marian Mae M.|PHIC']['mis']);
        $this->assertSame(0.06, $byKey['YAMIT, Marian Mae M.|PHIC']['diff']);
        $this->assertSame('PHIC EE Share', $byKey['YAMIT, Marian Mae M.|PHIC']['label']);
        $this->assertSame('real', $r['details'][0]['kind']);                          // real differences are listed first
    }

    public function test_an_employee_on_one_side_only_is_reported_as_missing(): void
    {
        [$p, $parsed] = $this->matched();
        PayrollPeriodLine::where('period_id', $p->id)->where('name', 'YAMIT, Marian Mae M.')->first()->delete();
        $extra = User::factory()->create(['name' => 'Only, Mis', 'emp_category' => 'Plantilla Teaching', 'status' => 'active']);
        $p->lines()->create(['user_id' => $extra->id, 'serial' => 9, 'section' => 'FACULTY', 'name' => 'Only, Mis']);

        $r = $this->svc()->compare($p, $parsed);

        $this->assertEqualsCanonicalizing(['missing_in_mis', 'missing_in_excel'], $this->kinds($r));
        $this->assertSame(1, $r['summary']['missing_in_mis']);
        $this->assertSame(1, $r['summary']['missing_in_excel']);
        $this->assertSame('YAMIT, Marian Mae M.', collect($r['details'])->firstWhere('kind', 'missing_in_mis')['name']);
    }

    public function test_a_net_pay_difference_is_reported_on_the_row_and_in_the_totals(): void
    {
        [$p, $parsed] = $this->matched();
        PayrollPeriodLine::where('period_id', $p->id)->where('name', 'ABAR, Emmalou C.')->first()->update(['net' => 100, 'gross' => 200]);

        $r = $this->svc()->compare($p, $parsed);

        $comps = collect($r['details'])->where('name', 'ABAR, Emmalou C.')->pluck('component')->all();
        $this->assertContains('NET', $comps);
        $this->assertContains('GROSS', $comps);
        $this->assertNotSame(0.0, $r['summary']['totals']['diff']['net']);
    }

    public function test_an_error_cell_in_the_excel_counts_as_zero(): void
    {
        [$p, $parsed] = $this->matched(['error_in' => 'bir']);
        $this->bump($p, 'ABAR, Emmalou C.', 'BIR', 3060.73);          // the MIS has the real BIR; the Excel cell is #REF!

        $r = $this->svc()->compare($p, $parsed);
        $d = collect($r['details'])->first(fn ($d) => $d['component'] === 'BIR' && $d['name'] === 'ABAR, Emmalou C.');

        $this->assertSame('real', $d['kind']);
        $this->assertSame(0.0, $d['excel']);
        $this->assertSame(3060.73, $d['mis']);
    }

    public function test_names_are_matched_through_an_alias(): void
    {
        [$p, $parsed] = $this->matched([], ['YAMIT, Marian Mae M.' => 'Totally Different Name']);
        PayrollNameAlias::create(['alias_name' => 'YAMIT, MARIAN MAE M', 'user_id' => $this->users['YAMIT, Marian Mae M.']->id, 'created_by' => $this->users['ABAR, Emmalou C.']->id]);

        $r = $this->svc()->compare($p, $parsed);

        $this->assertSame([], $r['details']);
        $this->assertSame(2, $r['summary']['matched']);
    }

    public function test_a_run_is_recorded_with_its_summary_and_details(): void
    {
        [$p, $parsed] = $this->matched();
        $this->bump($p, 'ABAR, Emmalou C.', 'BIR', 10);
        $r = $this->svc()->compare($p, $parsed);

        $run = $this->svc()->record($p, $r, 'ACU Nov.xlsx', 'NOVEMBER', 'payroll/variance/x.xlsx', null);

        $this->assertSame(1, $run->fresh()->summary['real']);
        $this->assertSame('BIR', $run->fresh()->details[0]['component']);
        $this->assertSame('payroll/variance/x.xlsx', $run->s3_key);
        $this->assertSame($p->id, $run->period_id);
    }
}
