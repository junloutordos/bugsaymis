<?php

namespace Tests\Feature\Payroll;

use App\Services\Payroll\Workbench\PayrollSheetParser;
use Tests\Support\PayrollWorkbookFactory;
use Tests\TestCase;

class PayrollSheetParserTest extends TestCase
{
    private string $file;

    protected function setUp(): void
    {
        parent::setUp();
        $this->file = sys_get_temp_dir().'/payroll-parser-'.uniqid().'.xlsx';
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
        parent::tearDown();
    }

    private function parser(): PayrollSheetParser
    {
        return new PayrollSheetParser();
    }

    private function oct(array $extra = []): array
    {
        return $extra + ['title' => 'OCTOBER', 'payroll_no' => '2026-10-010', 'period' => 'OCTOBER 1-31, 2026', 'layout' => 'oct', 'rows' => [
            ['name' => 'ABAR, Emmalou C.', 'position' => 'AO III', 'section' => 'STAFF', 'basic' => 38764, 'pera' => 2000, 'bir' => 3060.73, 'phic' => 969.1, 'pagibig_ee' => 200,
                'coop' => 2297.9, 'landbank' => 7891.88, 'loans' => ['gsis:GFAL' => 9634.44, 'gsis:MPL' => 4992.99, 'pagibig:MPL' => 1400, 'pagibig:SAFE' => 300, 'gsis:CONSO LOAN' => 120.5]],
            ['name' => 'YAMIT, Marian Mae M.', 'position' => 'SST IV', 'section' => 'FACULTY', 'basic' => 81796, 'pera' => '=2000-2.47', 'lates' => '=ROUND(81796/22/8/60*13,2)', 'bir' => 13036.63, 'phic' => 2044.9, 'pagibig_ee' => 200],
        ]];
    }

    private function jan(): array
    {
        return ['title' => 'JANUARY', 'payroll_no' => '2026-01-001', 'period' => 'JANUARY 1-31, 2026', 'layout' => 'jan', 'rows' => [
            ['name' => 'ABAR, Emmalou C.', 'position' => 'AO III', 'section' => 'STAFF', 'basic' => 36000, 'pera' => 2000, 'bir' => 2500, 'phic' => 900, 'pagibig_ee' => 200,
                'landbank' => 500, 'loans' => ['gsis:GFAL' => 9000, 'gsis:MPL' => 4000, 'pagibig:MPL' => 1200]],
        ]];
    }

    public function test_sheet_names_and_months(): void
    {
        PayrollWorkbookFactory::make($this->file, [$this->jan(), $this->oct(), $this->oct(['title' => 'OCTOBER (2)'])]);

        $this->assertSame(['JANUARY', 'OCTOBER', 'OCTOBER (2)'], $this->parser()->sheetNames($this->file));
        $this->assertSame(10, $this->parser()->monthOf('OCTOBER (2)'));
        $this->assertSame(1, $this->parser()->monthOf('january'));
        $this->assertNull($this->parser()->monthOf('Notes'));
    }

    public function test_meta_comes_from_the_header_block(): void
    {
        PayrollWorkbookFactory::make($this->file, [$this->oct()]);
        $meta = $this->parser()->parse($this->file, 'OCTOBER')['meta'];

        $this->assertSame('2026-10-010', $meta['payroll_no']);
        $this->assertSame(10, $meta['month']);
        $this->assertSame(2026, $meta['year']);
        $this->assertSame('01101101', $meta['fund_cluster']);
    }

    public function test_rows_carry_name_position_section_and_calculated_values(): void
    {
        PayrollWorkbookFactory::make($this->file, [$this->oct()]);
        $r = $this->parser()->parse($this->file, 'OCTOBER');

        $this->assertCount(2, $r['rows']);
        [$abar, $yamit] = $r['rows'];
        $this->assertSame(['STAFF', 'FACULTY'], [$abar['section'], $yamit['section']]);
        $this->assertSame('ABAR, Emmalou C.', $abar['name']);
        $this->assertSame('AO III', $abar['position']);
        $this->assertSame(1, $abar['serial']);
        $this->assertSame(3488.76, $abar['amounts']['GSIS_RLIP']);                 // =D*0.09 calculated
        $this->assertSame(40764.0, $abar['gross']);
        $this->assertSame(1997.53, $yamit['amounts']['PERA']);                      // =2000-2.47
        $this->assertSame(round(81796 / 22 / 8 / 60 * 13, 2), $yamit['amounts']['TARDINESS_LAWOP']);
        $this->assertEqualsWithDelta($abar['net'] / 2, $abar['first_half'], 0.01);
        $this->assertEqualsWithDelta($abar['net'], $abar['first_half'] + $abar['second_half'], 0.001);
    }

    public function test_column_drift_between_layouts_still_maps_every_amount_to_the_right_component(): void
    {
        PayrollWorkbookFactory::make($this->file, [$this->jan(), $this->oct()]);

        $oct = $this->parser()->parse($this->file, 'OCTOBER')['rows'][0]['amounts'];
        $this->assertSame(9634.44, $oct['GSIS_GFAL']);
        $this->assertSame(4992.99, $oct['GSIS_MPL']);                               // MPL under GSIS
        $this->assertSame(1400.0, $oct['HDMF_MPL']);                                // MPL under PAG-IBIG is a different component
        $this->assertSame(300.0, $oct['HDMF_SAFE']);
        $this->assertSame(120.5, $oct['GSIS_CONSO']);
        $this->assertSame(2297.9, $oct['COOP']);
        $this->assertSame(7891.88, $oct['LANDBANK']);
        $this->assertSame(969.1, $oct['PHIC']);
        $this->assertSame(200.0, $oct['PAGIBIG_EE']);

        $jan = $this->parser()->parse($this->file, 'JANUARY')['rows'][0]['amounts'];
        $this->assertSame(9000.0, $jan['GSIS_GFAL']);
        $this->assertSame(4000.0, $jan['GSIS_MPL']);
        $this->assertSame(1200.0, $jan['HDMF_MPL']);
        $this->assertSame(500.0, $jan['LANDBANK']);
        $this->assertSame(900.0, $jan['PHIC']);
        $this->assertArrayNotHasKey('COOP', $jan);                                  // the January layout has no such column
    }

    public function test_the_grand_total_row_is_returned_separately(): void
    {
        PayrollWorkbookFactory::make($this->file, [$this->oct()]);
        $r = $this->parser()->parse($this->file, 'OCTOBER');

        $this->assertCount(2, $r['rows']);
        $this->assertEqualsWithDelta(array_sum(array_column($r['rows'], 'net')), $r['totals']['net'], 0.01);
        $this->assertEqualsWithDelta(array_sum(array_column($r['rows'], 'gross')), $r['totals']['gross'], 0.01);
    }

    public function test_a_ref_error_cell_is_zero_and_reported(): void
    {
        $spec = $this->oct();
        $spec['rows'][0]['error_in'] = 'bir';
        PayrollWorkbookFactory::make($this->file, [$spec]);

        $r = $this->parser()->parse($this->file, 'OCTOBER');

        $this->assertSame(0.0, $r['rows'][0]['amounts']['BIR']);
        $this->assertNotEmpty($r['rows'][0]['error_cells']);
        $this->assertSame(13036.63, $r['rows'][1]['amounts']['BIR']);
    }

    public function test_an_unknown_header_is_reported_and_does_not_break_the_others(): void
    {
        $spec = $this->oct(['extra_header' => 'Mystery Fund']);
        $spec['rows'][0]['extra'] = 55;
        PayrollWorkbookFactory::make($this->file, [$spec]);

        $r = $this->parser()->parse($this->file, 'OCTOBER');

        $this->assertSame(['Mystery Fund'], $r['unmapped_columns']);
        $this->assertSame(9634.44, $r['rows'][0]['amounts']['GSIS_GFAL']);
        $this->assertSame(969.1, $r['rows'][0]['amounts']['PHIC']);
    }

    public function test_a_shorter_month_label_for_the_second_half_and_helper_columns_are_understood(): void
    {
        $spec = $this->oct(['second_label' => '16-30', 'helper_columns' => true]);
        PayrollWorkbookFactory::make($this->file, [$spec]);

        $r = $this->parser()->parse($this->file, 'OCTOBER');

        $abar = $r['rows'][0];
        $this->assertEqualsWithDelta($abar['net'], $abar['first_half'] + $abar['second_half'], 0.001);
        $this->assertGreaterThan(0, $abar['second_half']);                           // "16-30" is the second half, not an unknown column
        $this->assertSame([], $r['unmapped_columns']);                               // Gross/2 and 1st half are known helper columns
    }
}
