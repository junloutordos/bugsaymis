<?php

namespace Tests\Feature\Payroll;

use App\Models\Payroll\PayrollPeriod;
use App\Models\Payroll\PayrollVarianceRun;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\PayrollWorkbookFactory;
use Tests\TestCase;

class PayrollVarianceHttpTest extends TestCase
{
    use RefreshDatabase;

    private string $file;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('s3');
        $this->file = sys_get_temp_dir().'/payroll-var-http-'.uniqid().'.xlsx';
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
        parent::tearDown();
    }

    private function user(array $perms): User
    {
        $role = Role::create(['name' => 'PV '.uniqid()]);
        foreach ($perms as $p) {
            $role->permissions()->attach(Permission::firstOrCreate(['name' => $p], ['module' => 'Payroll', 'description' => $p])->id);
        }
        $u = User::factory()->create(['account_type' => 'admin']);
        $u->roles()->attach($role->id);

        return $u;
    }

    private function editor(): User
    {
        return $this->user(['payroll.workbench.view', 'payroll.workbench.edit', 'payroll.reports.view']);
    }

    private function period(string $sheetTitle = 'NOVEMBER'): PayrollPeriod
    {
        $emp = User::factory()->create(['name' => 'ABAR, Emmalou C.', 'emp_category' => 'Plantilla Non-Teaching', 'account_type' => 'employee', 'status' => 'active']);
        PayrollWorkbookFactory::make($this->file, [['title' => $sheetTitle, 'payroll_no' => '2026-11-001', 'period' => 'NOVEMBER 1-30, 2026', 'layout' => 'oct', 'rows' => [
            ['name' => 'ABAR, Emmalou C.', 'position' => 'AO III', 'section' => 'STAFF', 'basic' => 38764, 'pera' => 2000, 'bir' => 3060.73, 'phic' => 969.1, 'pagibig_ee' => 200],
        ]]]);
        $p = PayrollPeriod::create(['year' => 2026, 'month' => 11, 'payroll_no' => '2026-11-001', 'fund_cluster' => '01101101', 'status' => 'computed', 'attendance_year' => 2026, 'attendance_month' => 10]);
        $p->lines()->create(['user_id' => $emp->id, 'serial' => 1, 'section' => 'STAFF', 'name' => 'ABAR, Emmalou C.', 'basic' => 38764, 'gross' => 40764, 'total_deductions' => 7718.59, 'net' => 33045.41]);

        return $p;
    }

    private function body(?string $sheet = null): array
    {
        return ['file_base64' => 'data:application/vnd.openxmlformats-officedocument.spreadsheetml.sheet;base64,'.base64_encode(file_get_contents($this->file)), 'filename' => 'ACU Nov.xlsx'] + ($sheet ? ['sheet' => $sheet] : []);
    }

    public function test_guests_and_unauthorised_users_are_kept_out(): void
    {
        $p = $this->period();
        $this->get(route('payroll.variance.index'))->assertRedirect();
        $this->actingAs($this->user([]))->get(route('payroll.variance.index'))->assertForbidden();
        $this->actingAs($this->user(['payroll.reports.view']))->postJson(route('payroll.variance.compare', $p), $this->body())->assertForbidden();
    }

    public function test_uploading_the_workbook_compares_stores_the_file_and_returns_the_summary(): void
    {
        $p = $this->period();

        $r = $this->actingAs($this->editor())->postJson(route('payroll.variance.compare', $p), $this->body())->assertOk();

        $this->assertSame(1, $r->json('summary.matched'));
        $this->assertGreaterThan(0, $r->json('summary.real'));                       // the MIS line has no component amounts
        $run = PayrollVarianceRun::findOrFail($r->json('run_id'));
        $this->assertSame('NOVEMBER', $run->sheet_name);
        $this->assertStringStartsWith('payroll/variance/', $run->s3_key);
        Storage::disk('s3')->assertExists($run->s3_key);
    }

    public function test_bad_uploads_are_refused(): void
    {
        $p = $this->period();
        $editor = $this->editor();

        $this->actingAs($editor)->postJson(route('payroll.variance.compare', $p), ['file_base64' => 'not base64 !!', 'filename' => 'x.xlsx'])->assertStatus(422);
        $this->actingAs($editor)->postJson(route('payroll.variance.compare', $p), ['file_base64' => base64_encode('plain text, not a zip'), 'filename' => 'x.xlsx'])->assertStatus(422);
        $this->actingAs($editor)->postJson(route('payroll.variance.compare', $p), ['file_base64' => base64_encode('PK'.str_repeat('A', 10 * 1024 * 1024)), 'filename' => 'x.xlsx'])->assertStatus(422);
        $this->assertSame(0, PayrollVarianceRun::count());
    }

    public function test_a_workbook_without_the_months_sheet_asks_which_sheet_to_use(): void
    {
        $p = $this->period('SHEET ONE');

        $r = $this->actingAs($this->editor())->postJson(route('payroll.variance.compare', $p), $this->body())->assertOk();
        $this->assertTrue($r->json('choose_sheet'));
        $this->assertSame(['SHEET ONE'], $r->json('sheets'));
        $this->assertSame(0, PayrollVarianceRun::count());

        $this->actingAs($this->editor())->postJson(route('payroll.variance.compare', $p), $this->body('SHEET ONE'))->assertOk()->assertJsonStructure(['run_id', 'summary']);
    }

    public function test_results_page_json_and_excel_export(): void
    {
        $p = $this->period();
        $editor = $this->editor();
        $id = $this->actingAs($editor)->postJson(route('payroll.variance.compare', $p), $this->body())->json('run_id');

        $this->actingAs($editor)->getJson(route('payroll.variance.show', $id))->assertOk()->assertJsonPath('run.filename', 'ACU Nov.xlsx')->assertJsonStructure(['run' => ['summary', 'details']]);
        $this->actingAs($editor)->get(route('payroll.variance.export', $id))->assertOk();
        $this->actingAs($editor)->get(route('payroll.variance.index'))
            ->assertInertia(fn (Assert $a) => $a->component('Payroll/Variance/Index', false)->has('periods', 1)->has('runs', 1));
    }
}
