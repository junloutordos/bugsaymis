<?php

namespace Tests\Feature\Payroll;

use App\Models\Payroll\PayrollComponent;
use App\Models\Payroll\PayrollPeriod;
use App\Models\Payroll\PayrollPeriodLine;
use App\Models\Payroll\PayrollVarianceRun;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Payroll\Workbench\PayrollHistoryImporter;
use App\Services\Payroll\Workbench\PayrollSheetParser;
use App\Services\Payroll\Workbench\PayrollVarianceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\Support\PayrollWorkbookFactory;
use Tests\TestCase;

/** Regression tests for the 2026-11-02 code-review findings on Phase 3 (history import and variance). */
class PayrollPhase3ReviewTest extends TestCase
{
    use RefreshDatabase;

    private string $file;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('s3');
        $this->file = sys_get_temp_dir().'/payroll-p3-'.uniqid().'.xlsx';
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
        parent::tearDown();
    }

    private function sheet(string $title, string $period, array $over = [], ?array $rows = null): array
    {
        return $over + ['title' => $title, 'payroll_no' => '2026-'.substr($period, 0, 0).'01-001', 'period' => $period, 'layout' => 'oct', 'rows' => $rows ?? [
            ['name' => 'ABAR, Emmalou C.', 'position' => 'AO III', 'section' => 'STAFF', 'basic' => 38764, 'pera' => 2000, 'bir' => 3060.73, 'phic' => 969.1, 'pagibig_ee' => 200],
            ['name' => 'YAMIT, Marian Mae M.', 'position' => 'SST IV', 'section' => 'FACULTY', 'basic' => 81796, 'pera' => 2000, 'bir' => 13036.63, 'phic' => 2044.9, 'pagibig_ee' => 200],
        ]];
    }

    private function user(string $name): User
    {
        return User::factory()->create(['name' => $name, 'emp_category' => 'Plantilla Teaching', 'account_type' => 'employee', 'status' => 'active']);
    }

    public function test_the_month_option_limits_what_is_written(): void
    {
        $this->user('ABAR, Emmalou C.');
        $this->user('YAMIT, Marian Mae M.');
        PayrollWorkbookFactory::make($this->file, [$this->sheet('MARCH', 'MARCH 1-31, 2026'), $this->sheet('OCTOBER', 'OCTOBER 1-31, 2026')]);

        $this->artisan('payroll:import-history', ['file' => $this->file, '--month' => ['10'], '--apply' => true])->assertExitCode(0);

        $this->assertSame([10], PayrollPeriod::pluck('month')->all());
    }

    public function test_a_probable_name_match_is_held_back_not_written(): void
    {
        $this->user('ABAR, Emmalou C.');
        $this->user('Marian Mae Yamit');                                  // last name + first initial only: a guess
        PayrollWorkbookFactory::make($this->file, [$this->sheet('OCTOBER', 'OCTOBER 1-31, 2026')]);

        $r = app(PayrollHistoryImporter::class)->run($this->file, [], true, null);

        $this->assertSame(1, PayrollPeriodLine::count());
        $this->assertSame(['YAMIT, Marian Mae M.'], $r['months'][0]['probable']);
        $this->assertSame(1, $r['months'][0]['matched']);
    }

    public function test_an_amount_with_no_matching_catalogue_component_is_reported(): void
    {
        $this->user('ABAR, Emmalou C.');
        PayrollComponent::where('code', 'HDMF_SAFE')->delete();
        $rows = [['name' => 'ABAR, Emmalou C.', 'position' => 'AO III', 'section' => 'STAFF', 'basic' => 38764, 'pera' => 2000, 'phic' => 969.1, 'pagibig_ee' => 200, 'loans' => ['pagibig:SAFE' => 300]]];
        PayrollWorkbookFactory::make($this->file, [$this->sheet('OCTOBER', 'OCTOBER 1-31, 2026', [], $rows)]);

        $r = app(PayrollHistoryImporter::class)->run($this->file, [], false, null);

        $this->assertSame(['HDMF_SAFE'], $r['months'][0]['unknown_components']);
    }

    public function test_serial_numbers_that_are_formulas_are_read(): void
    {
        PayrollWorkbookFactory::make($this->file, [$this->sheet('OCTOBER', 'OCTOBER 1-31, 2026', ['serial_formula' => true])]);

        $rows = app(PayrollSheetParser::class)->parse($this->file, 'OCTOBER')['rows'];

        $this->assertCount(2, $rows);
        $this->assertSame([1, 2], array_column($rows, 'serial'));
    }

    public function test_a_formula_that_points_at_another_sheet_is_resolved(): void
    {
        PayrollWorkbookFactory::make($this->file, [$this->sheet('OCTOBER', 'OCTOBER 1-31, 2026')]);
        $book = IOFactory::load($this->file);
        $rates = $book->createSheet();
        $rates->setTitle('RATES');
        $rates->setCellValue('A1', 123.45);
        $book->getSheetByName('OCTOBER')->setCellValue('H11', '=RATES!A1');            // the BIR cell of the first employee
        IOFactory::createWriter($book, 'Xlsx')->save($this->file);

        $r = app(PayrollSheetParser::class)->parse($this->file, 'OCTOBER');

        $this->assertSame(123.45, $r['rows'][0]['amounts']['BIR']);
        $this->assertSame([], $r['rows'][0]['error_cells']);
    }

    public function test_a_duplicate_excel_row_is_not_compared_twice(): void
    {
        $u = $this->user('ABAR, Emmalou C.');
        $rows = [
            ['name' => 'ABAR, Emmalou C.', 'position' => 'AO III', 'section' => 'STAFF', 'basic' => 38764, 'pera' => 2000, 'bir' => 3060.73, 'phic' => 969.1, 'pagibig_ee' => 200],
            ['name' => 'ABAR, Emmalou C.', 'position' => 'AO III', 'section' => 'STAFF', 'basic' => 38764, 'pera' => 2000, 'bir' => 3060.73, 'phic' => 969.1, 'pagibig_ee' => 200],
        ];
        PayrollWorkbookFactory::make($this->file, [$this->sheet('NOVEMBER', 'NOVEMBER 1-30, 2026', [], $rows)]);
        $parsed = app(PayrollSheetParser::class)->parse($this->file, 'NOVEMBER');
        $p = PayrollPeriod::create(['year' => 2026, 'month' => 11, 'payroll_no' => 'M-1', 'fund_cluster' => '01101101', 'status' => 'computed', 'attendance_year' => 2026, 'attendance_month' => 10]);
        $p->lines()->create(['user_id' => $u->id, 'serial' => 1, 'section' => 'STAFF', 'name' => 'ABAR, Emmalou C.']);

        $r = app(PayrollVarianceService::class)->compare($p, $parsed);

        $dups = array_filter($r['details'], fn ($d) => str_contains((string) $d['label'], 'Duplicate'));
        $this->assertCount(1, $dups);
        $this->assertSame(1, $r['summary']['matched']);
        $perItem = array_count_values(array_map(fn ($d) => $d['component'] ?? 'x', array_filter($r['details'], fn ($d) => $d['name'] === 'ABAR, Emmalou C.' && $d['component'])));
        $this->assertSame(1, $perItem['NET'] ?? 0);                         // compared once, not twice
    }

    public function test_a_sheet_with_no_employee_rows_is_refused_and_nothing_is_stored(): void
    {
        $role = Role::create(['name' => 'PV '.uniqid()]);
        foreach (['payroll.workbench.view', 'payroll.workbench.edit', 'payroll.reports.view'] as $perm) {
            $role->permissions()->attach(Permission::firstOrCreate(['name' => $perm], ['module' => 'Payroll', 'description' => $perm])->id);
        }
        $u = User::factory()->create(['account_type' => 'admin']);
        $u->roles()->attach($role->id);
        PayrollWorkbookFactory::make($this->file, [$this->sheet('NOVEMBER', 'NOVEMBER 1-30, 2026', [], [])]);
        $p = PayrollPeriod::create(['year' => 2026, 'month' => 11, 'payroll_no' => 'M-2', 'fund_cluster' => '01101101', 'status' => 'computed', 'attendance_year' => 2026, 'attendance_month' => 10]);

        $this->actingAs($u)->postJson(route('payroll.variance.compare', $p), ['file_base64' => base64_encode(file_get_contents($this->file)), 'filename' => 'empty.xlsx'])
            ->assertStatus(422);

        $this->assertSame(0, PayrollVarianceRun::count());
        $this->assertSame([], Storage::disk('s3')->allFiles());
    }
}
