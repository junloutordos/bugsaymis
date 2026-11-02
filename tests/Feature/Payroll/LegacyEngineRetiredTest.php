<?php

namespace Tests\Feature\Payroll;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/** The old PayrollRun engine is gone; everything that replaced it (and the one HR report that lived beside it) still works. */
class LegacyEngineRetiredTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_legacy_routes_no_longer_exist(): void
    {
        foreach (['index', 'create', 'store', 'show', 'process', 'approve', 'release', 'cancel', 'payslip.download', 'payslips.zip',
            'reports.register', 'reports.deductions', 'allowances.index', 'allowances.store', 'allowances.update', 'allowances.toggle'] as $name) {
            $this->assertFalse(Route::has('payroll.'.$name), "payroll.{$name} should be retired");
        }
    }

    public function test_the_replacement_routes_all_resolve(): void
    {
        foreach (['workbench.index', 'workbench.show', 'cashier.index', 'my-payslips.index', 'loans.index', 'reports.index', 'reports.remittance',
            'variance.index', 'signatories.index', 'salary-basis.index'] as $name) {
            $this->assertTrue(Route::has('payroll.'.$name), "payroll.{$name} must still exist");
        }
    }

    public function test_the_legacy_classes_are_gone(): void
    {
        // Checked by source file (not class_exists) so a stale optimised classmap cannot trip the autoloader.
        foreach (['App\\Models\\Payroll\\PayrollRun', 'App\\Models\\Payroll\\PayrollRecord', 'App\\Models\\Payroll\\PayrollAllowance', 'App\\Models\\Payroll\\PayrollDeduction',
            'App\\Models\\Payroll\\EmployeeDeductionConfig', 'App\\Models\\Payroll\\AllowanceType', 'App\\Http\\Controllers\\Payroll\\PayrollRunController',
            'App\\Http\\Controllers\\Payroll\\PayslipController', 'App\\Http\\Controllers\\HR\\AllowanceTypeController', 'App\\Services\\Payroll\\PayrollService',
            'App\\Services\\Payroll\\PayslipService', 'App\\Services\\Payroll\\ReportService', 'App\\Services\\Payroll\\DeductionComputerService',
            'App\\Jobs\\Payroll\\ProcessPayrollRun', 'App\\Jobs\\Payroll\\ComputeEmployeePayroll', 'App\\Jobs\\Payroll\\UpdatePayrollRunTotals'] as $class) {
            $file = base_path('app/'.str_replace('\\', '/', substr($class, 4)).'.php');
            $this->assertFileDoesNotExist($file, "{$class} should be removed");
        }
    }

    public function test_the_payroll_url_sends_people_to_the_workbench(): void
    {
        $role = Role::create(['name' => 'R '.uniqid()]);
        $role->permissions()->attach(Permission::firstOrCreate(['name' => 'payroll.workbench.view'], ['module' => 'Payroll', 'description' => 'v'])->id);
        $u = User::factory()->create(['account_type' => 'admin']);
        $u->roles()->attach($role->id);

        $this->actingAs($u)->get('/payroll')->assertRedirect(route('payroll.workbench.index'));
        $this->actingAs($u)->get('/payroll/123')->assertNotFound();
    }

    public function test_the_hr_dtr_monthly_summary_report_still_works(): void
    {
        $this->assertTrue(Route::has('hr.reports.dtr'));

        $role = Role::create(['name' => 'D '.uniqid()]);
        $role->permissions()->attach(Permission::firstOrCreate(['name' => 'hr.dtr.view'], ['module' => 'HR', 'description' => 'v'])->id);
        $u = User::factory()->create(['account_type' => 'admin']);
        $u->roles()->attach($role->id);

        $r = $this->actingAs($u)->get(route('hr.reports.dtr', ['year' => 2026, 'month' => 10]));
        $r->assertOk();
        $this->assertSame('application/pdf', $r->headers->get('Content-Type'));
        $this->actingAs(User::factory()->create(['account_type' => 'admin']))->get(route('hr.reports.dtr', ['year' => 2026, 'month' => 10]))->assertForbidden();
    }

    public function test_the_withholding_hint_survives_the_move_of_the_tax_table(): void
    {
        $this->assertSame(7392.0, \App\Services\Payroll\Workbench\PayrollRules::birHint(60000, 0, 5400, 1500, 200));
        $this->assertSame(0.0, \App\Services\Payroll\Workbench\PayrollRules::birHint(22000, 0, 1800, 500, 200));
    }
}
