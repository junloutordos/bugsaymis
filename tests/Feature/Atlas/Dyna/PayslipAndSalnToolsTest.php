<?php

namespace Tests\Feature\Atlas\Dyna;

use App\Models\Payroll\PayrollBatch;
use App\Models\Payroll\PayrollItem;
use App\Models\Permission;
use App\Models\Role;
use App\Models\SALN\SalnRecord;
use App\Models\User;
use App\Services\Atlas\Dyna\DynaToolRegistry;
use App\Services\Atlas\Dyna\Tools\GetMyPayslipsTool;
use App\Services\Atlas\Dyna\Tools\GetMySalnStatusTool;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PayslipAndSalnToolsTest extends TestCase
{
    use RefreshDatabase;

    private function payslip(User $u, int $month, int $year, float $net): PayrollItem
    {
        $batch = PayrollBatch::create([
            'payroll_no' => 'T-'.uniqid(), 'disbursement_type' => ['monthly_salary'], 'period_start' => sprintf('%04d-%02d-01', $year, $month),
            'period_end' => sprintf('%04d-%02d-28', $year, $month), 'month' => $month, 'year' => $year, 'uploaded_by' => User::factory()->create()->id,
        ]);

        return PayrollItem::create(['batch_id' => $batch->id, 'month' => $month, 'year' => $year, 'matched_user_id' => $u->id,
            'gross_earnings' => $net + 5000, 'total_deductions' => 5000, 'net_pay' => $net]);
    }

    public function test_my_payslips_shows_only_my_own_newest_first_with_the_amounts(): void
    {
        $me = User::factory()->create();
        $other = User::factory()->create();
        $this->payslip($me, 9, 2026, 30000);
        $this->payslip($me, 10, 2026, 31000);
        $this->payslip($other, 10, 2026, 99999);

        $out = app(GetMyPayslipsTool::class)->execute($me, []);
        $rows = collect($out['ui'])->firstWhere('type', 'table')['rows'];

        $this->assertSame(2, $out['total']);
        $this->assertCount(2, $rows);
        $this->assertSame('October 2026', $rows[0]['period']);
        $this->assertEquals(31000, $rows[0]['net']);
        $this->assertStringNotContainsString('99999', json_encode($out));
    }

    public function test_a_year_filter_and_an_empty_result_are_handled(): void
    {
        $me = User::factory()->create();
        $this->payslip($me, 12, 2025, 28000);

        $this->assertSame(0, app(GetMyPayslipsTool::class)->execute($me, ['year' => 2026])['total']);
        $this->assertSame(1, app(GetMyPayslipsTool::class)->execute($me, ['year' => 2025])['total']);
    }

    public function test_my_saln_status_lists_my_filings_only_and_never_the_assets(): void
    {
        $me = User::factory()->create();
        $other = User::factory()->create();
        SalnRecord::create(['user_id' => $me->id, 'year' => 2025, 'as_of_date' => '2025-12-31', 'status' => 'submitted', 'total_assets' => 7777777]);
        SalnRecord::create(['user_id' => $other->id, 'year' => 2025, 'as_of_date' => '2025-12-31', 'status' => 'approved', 'total_assets' => 1]);

        $out = app(GetMySalnStatusTool::class)->execute($me, []);
        $json = json_encode($out);

        $this->assertSame(1, $out['total']);
        $this->assertStringContainsString('2025', $json);
        $this->assertStringNotContainsString('7777777', $json);
    }

    public function test_the_registry_offers_payslips_to_everyone_and_saln_to_those_who_file_one(): void
    {
        $staff = User::factory()->create();
        $filer = User::factory()->create();
        $role = Role::firstOrCreate(['name' => 'Filer']);
        $role->permissions()->syncWithoutDetaching([Permission::firstOrCreate(['name' => 'saln.create'], ['module' => 'T', 'description' => 'x'])->id]);
        $filer->roles()->attach($role);

        $registry = app(DynaToolRegistry::class);
        $this->assertContains('get_my_payslips', $registry->forUser($staff->fresh())->toolNames());
        $this->assertNotContains('get_my_saln_status', $registry->forUser($staff->fresh())->toolNames());
        $this->assertContains('get_my_saln_status', $registry->forUser($filer->fresh())->toolNames());
    }
}
