<?php

namespace Tests\Feature\Payroll;

use App\Models\Payroll\PayrollComponent;
use App\Models\Payroll\PayrollLineAmount;
use App\Models\Payroll\PayrollNameAlias;
use App\Models\Payroll\PayrollPeriod;
use App\Models\Payroll\PayrollPeriodLine;
use App\Models\User;
use App\Services\Payroll\Workbench\PayrollHistoryImporter;
use App\Services\Payroll\Workbench\PayrollPeriodException;
use App\Services\Payroll\Workbench\PayrollPeriodService;
use App\Services\Payroll\Workbench\PayrollSheetParser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Support\PayrollWorkbookFactory;
use Tests\TestCase;

class PayrollHistoryImportTest extends TestCase
{
    use RefreshDatabase;

    private string $file;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('s3');
        $this->file = sys_get_temp_dir().'/payroll-history-'.uniqid().'.xlsx';
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
        parent::tearDown();
    }

    private function user(string $name, string $cat = 'Plantilla Teaching'): User
    {
        return User::factory()->create(['name' => $name, 'emp_category' => $cat, 'account_type' => 'employee', 'status' => 'active']);
    }

    private function sheet(string $title, string $layout, int $month, float $abarBasic = 38764, bool $withYamit = true): array
    {
        $names = [1 => 'JANUARY', 10 => 'OCTOBER'];
        $rows = [['name' => 'ABAR, Emmalou C.', 'position' => 'AO III', 'section' => 'STAFF', 'basic' => $abarBasic, 'pera' => 2000, 'bir' => 3060.73, 'phic' => 969.1, 'pagibig_ee' => 200,
            'loans' => ['gsis:GFAL' => 9634.44, 'pagibig:MPL' => 1400]]];
        if ($withYamit) {
            $rows[] = ['name' => 'YAMIT, Marian Mae M.', 'position' => 'SST IV', 'section' => 'FACULTY', 'basic' => 81796, 'pera' => 2000, 'bir' => 13036.63, 'phic' => 2044.9, 'pagibig_ee' => 200];
        }

        return ['title' => $title, 'payroll_no' => sprintf('2026-%02d-010', $month), 'period' => $names[$month].' 1-31, 2026', 'layout' => $layout, 'rows' => $rows];
    }

    private function book(array $sheets): void
    {
        PayrollWorkbookFactory::make($this->file, $sheets);
    }

    private function importer(): PayrollHistoryImporter
    {
        return app(PayrollHistoryImporter::class);
    }

    private function usersAndBook(): void
    {
        $this->user('ABAR, Emmalou C.', 'Plantilla Non-Teaching');
        $this->user('YAMIT, Marian Mae M.');
        $this->book([$this->sheet('JANUARY', 'jan', 1), $this->sheet('OCTOBER', 'oct', 10)]);
    }

    public function test_a_dry_run_reports_counts_and_unmatched_names_and_writes_nothing(): void
    {
        $this->user('ABAR, Emmalou C.', 'Plantilla Non-Teaching');            // YAMIT is not in the system
        $this->book([$this->sheet('OCTOBER', 'oct', 10)]);

        $r = $this->importer()->run($this->file, [], false, null);

        $this->assertSame(0, PayrollPeriod::count());
        $this->assertNull($r['backup']);
        $m = $r['months'][0];
        $this->assertSame(10, $m['month']);
        $this->assertSame(2, $m['rows']);
        $this->assertSame(1, $m['matched']);
        $this->assertSame(['YAMIT, Marian Mae M.'], $m['unmatched']);
    }

    public function test_apply_creates_closed_imported_periods_with_the_sheets_numbers(): void
    {
        $this->usersAndBook();

        $r = $this->importer()->run($this->file, [], true, null);

        $this->assertSame(2, PayrollPeriod::count());
        $oct = PayrollPeriod::where('month', 10)->firstOrFail();
        $this->assertSame('closed', $oct->status);
        $this->assertSame('import', $oct->source);
        $this->assertSame('2026-10-010', $oct->payroll_no);
        $this->assertTrue($oct->isImported());

        $parsed = app(PayrollSheetParser::class)->parse($this->file, 'OCTOBER');
        $this->assertEqualsWithDelta($parsed['totals']['net'], (float) $oct->lines()->sum('net'), 0.01);
        $this->assertEqualsWithDelta($parsed['totals']['net'], (float) $oct->totals_json['net'], 0.01);

        $abar = PayrollPeriodLine::where('period_id', $oct->id)->where('name', 'ABAR, Emmalou C.')->firstOrFail();
        $this->assertSame('STAFF', $abar->section);
        $cell = fn ($code) => (float) PayrollLineAmount::where('line_id', $abar->id)->where('component_id', PayrollComponent::where('code', $code)->value('id'))->value('amount');
        $this->assertSame(9634.44, $cell('GSIS_GFAL'));
        $this->assertSame(1400.0, $cell('HDMF_MPL'));
        $this->assertSame(3488.76, $cell('GSIS_RLIP'));
        $this->assertNotNull($r['backup']);
    }

    public function test_the_source_workbook_is_backed_up_to_s3_before_rows_are_written(): void
    {
        $this->usersAndBook();

        $r = $this->importer()->run($this->file, [], true, null, 'ACU 2026.xlsx');

        $this->assertStringStartsWith('backups/payroll-history/', $r['backup']);
        $this->assertStringEndsWith('/ACU 2026.xlsx', $r['backup']);
        Storage::disk('s3')->assertExists($r['backup']);
    }

    public function test_only_the_chosen_sheet_of_a_duplicated_month_imports(): void
    {
        $this->user('ABAR, Emmalou C.', 'Plantilla Non-Teaching');
        $this->book([$this->sheet('OCTOBER', 'oct', 10, 30000, false), $this->sheet('OCTOBER (2)', 'oct', 10, 40000, false)]);

        $default = $this->importer()->run($this->file, [], false, null);
        $this->assertCount(2, $default['months']);
        $this->assertSame('OCTOBER (2)', collect($default['months'])->firstWhere('skipped_reason', null)['sheet']);
        $this->assertStringContainsString('duplicate', collect($default['months'])->firstWhere('sheet', 'OCTOBER')['skipped_reason']);

        $this->importer()->run($this->file, [10 => 'OCTOBER'], true, null);
        $this->assertSame(1, PayrollPeriod::where('month', 10)->count());
        $this->assertSame(30000.0, (float) PayrollPeriodLine::first()->basic);
    }

    public function test_an_unmatched_name_is_skipped_then_imported_after_an_alias_is_added(): void
    {
        $abar = $this->user('ABAR, Emmalou C.', 'Plantilla Non-Teaching');
        $yamit = $this->user('Totally Different Name');                     // stored under another name: the sheet name will not match
        $this->book([$this->sheet('OCTOBER', 'oct', 10)]);

        $first = $this->importer()->run($this->file, [], true, null);
        $this->assertSame(['YAMIT, Marian Mae M.'], $first['months'][0]['unmatched']);
        $this->assertSame(1, PayrollPeriodLine::count());

        PayrollNameAlias::create(['alias_name' => 'YAMIT, MARIAN MAE M', 'user_id' => $yamit->id, 'created_by' => $abar->id]);
        $second = $this->importer()->run($this->file, [], true, null);

        $this->assertSame([], $second['months'][0]['unmatched']);
        $this->assertSame(2, PayrollPeriodLine::count());
        $this->assertSame(1, PayrollPeriod::count());
    }

    public function test_running_it_again_creates_nothing_new(): void
    {
        $this->usersAndBook();
        $this->importer()->run($this->file, [], true, null);
        $lines = PayrollPeriodLine::count();
        $amounts = PayrollLineAmount::count();

        $this->importer()->run($this->file, [], true, null);

        $this->assertSame(2, PayrollPeriod::count());
        $this->assertSame($lines, PayrollPeriodLine::count());
        $this->assertSame($amounts, PayrollLineAmount::count());
    }

    public function test_a_month_that_already_has_a_mis_period_is_skipped(): void
    {
        $this->usersAndBook();
        PayrollPeriod::create(['year' => 2026, 'month' => 10, 'payroll_no' => 'MIS-1', 'fund_cluster' => '01101101', 'status' => 'computed', 'attendance_year' => 2026, 'attendance_month' => 9]);

        $r = $this->importer()->run($this->file, [], true, null);

        $oct = collect($r['months'])->firstWhere('month', 10);
        $this->assertStringContainsString('already exists', $oct['skipped_reason']);
        $this->assertSame('mis', PayrollPeriod::where('month', 10)->first()->source);
        $this->assertSame(0, PayrollPeriod::where('month', 10)->first()->lines()->count());
    }

    public function test_imported_periods_cannot_be_edited(): void
    {
        $this->usersAndBook();
        $this->importer()->run($this->file, [], true, null);
        $line = PayrollPeriodLine::first();

        $this->expectException(PayrollPeriodException::class);
        app(PayrollPeriodService::class)->setAmount($line, PayrollComponent::where('code', 'BIR')->first(), 1, '', null);
    }

    public function test_the_command_is_a_dry_run_unless_apply_is_given(): void
    {
        $this->usersAndBook();

        $this->artisan('payroll:import-history', ['file' => $this->file])->assertExitCode(0);
        $this->assertSame(0, PayrollPeriod::count());
        $this->artisan('payroll:import-history', ['file' => $this->file, '--apply' => true])->assertExitCode(0);
        $this->assertSame(2, PayrollPeriod::count());
    }
}
