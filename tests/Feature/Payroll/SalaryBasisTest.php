<?php

namespace Tests\Feature\Payroll;

use App\Models\AuditLog;
use App\Models\HR\EmployeeProfile;
use App\Models\Payroll\PayrollBatch;
use App\Models\Payroll\PayrollItem;
use App\Models\Payroll\PayrollSalaryBasis;
use App\Models\User;
use App\Services\HR\EmployeeMonthlySalaryResolver;
use App\Services\Payroll\Workbench\SalaryBasisService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SalaryBasisTest extends TestCase
{
    use RefreshDatabase;

    private function svc(): SalaryBasisService
    {
        return app(SalaryBasisService::class);
    }

    private function employee(string $cat = 'Plantilla Non-Teaching', string $status = 'active'): User
    {
        return User::factory()->create(['emp_category' => $cat, 'account_type' => 'employee', 'status' => $status]);
    }

    private function profileRate(User $u, float $rate): void
    {
        (new EmployeeProfile())->forceFill(['user_id' => $u->id, 'employment_type' => 'permanent', 'monthly_rate' => $rate])->save();
    }

    private function uploaded(User $u, int $year, int $month, float $basic): PayrollItem
    {
        $batch = PayrollBatch::create([
            'payroll_no' => 'T-'.uniqid(), 'disbursement_type' => ['monthly_salary'],
            'period_start' => sprintf('%04d-%02d-01', $year, $month), 'period_end' => sprintf('%04d-%02d-28', $year, $month),
            'month' => $month, 'year' => $year, 'uploaded_by' => User::factory()->create()->id,
        ]);

        return PayrollItem::create(['batch_id' => $batch->id, 'month' => $month, 'year' => $year, 'matched_user_id' => $u->id, 'basic_salary' => $basic]);
    }

    public function test_salary_basis_beats_profile_beats_payroll_upload(): void
    {
        $u = $this->employee();
        $this->uploaded($u, 2026, 9, 30000);
        $this->assertSame(['amount' => 30000.0, 'source' => 'payroll_upload', 'ref' => '2026-09'], $this->svc()->resolve($u, Carbon::parse('2026-11-30')));

        $this->profileRate($u, 31000);
        $this->assertSame('profile', $this->svc()->resolve($u, Carbon::parse('2026-11-30'))['source']);

        PayrollSalaryBasis::create(['user_id' => $u->id, 'monthly_rate' => 32000, 'effective_from' => '2026-10-01', 'source' => 'manual']);
        $r = $this->svc()->resolve($u, Carbon::parse('2026-11-30'));
        $this->assertSame(32000.0, $r['amount']);
        $this->assertSame('salary_basis', $r['source']);
    }

    public function test_a_basis_effective_after_the_date_is_ignored(): void
    {
        $u = $this->employee();
        PayrollSalaryBasis::create(['user_id' => $u->id, 'monthly_rate' => 40000, 'effective_from' => '2026-12-01', 'source' => 'manual']);
        $this->assertNull($this->svc()->resolve($u, Carbon::parse('2026-11-30')));
    }

    public function test_set_requires_a_reason_and_is_audited(): void
    {
        $u = $this->employee();
        $by = User::factory()->create();
        try {
            $this->svc()->set($u, 25000, Carbon::parse('2026-11-01'), '  ', $by->id);
            $this->fail('blank reason accepted');
        } catch (\InvalidArgumentException) {
            $this->assertTrue(true);
        }

        $b = $this->svc()->set($u, 25000, Carbon::parse('2026-11-01'), 'Step increment', $by->id, 11, 3);
        $this->assertSame('manual', $b->source);
        $this->assertSame('Step increment', $b->note);
        $this->assertSame(1, AuditLog::where('action', 'payroll_salary_basis_set')->count());
    }

    public function test_seed_from_payroll_items_is_dry_run_by_default_and_idempotent(): void
    {
        $a = $this->employee();
        $b = $this->employee('Plantilla Teaching');
        $this->employee('COS Teaching');                       // not Plantilla: ignored
        $this->uploaded($a, 2026, 8, 20000);
        $this->uploaded($a, 2026, 10, 21000);                  // latest wins
        $this->uploaded($b, 2026, 10, 50000);

        $dry = $this->svc()->seedFromPayrollItems(false);
        $this->assertSame(2, $dry['would_create']);
        $this->assertSame(0, PayrollSalaryBasis::count());

        $applied = $this->svc()->seedFromPayrollItems(true);
        $this->assertSame(2, $applied['created']);
        $basis = PayrollSalaryBasis::where('user_id', $a->id)->first();
        $this->assertSame('21000.00', $basis->monthly_rate);
        $this->assertSame('2026-10-01', $basis->effective_from->toDateString());
        $this->assertSame('payroll_upload', $basis->source);

        $again = $this->svc()->seedFromPayrollItems(true);
        $this->assertSame(0, $again['created']);
        $this->assertSame(2, PayrollSalaryBasis::count());
    }

    public function test_hr_resolver_reads_the_same_lookup(): void
    {
        $u = $this->employee();
        PayrollSalaryBasis::create(['user_id' => $u->id, 'monthly_rate' => 33000, 'effective_from' => '2026-09-01', 'source' => 'manual']);
        $r = app(EmployeeMonthlySalaryResolver::class)->resolve($u, 2026, 11);
        $this->assertSame(33000.0, $r['amount']);
        $this->assertSame('salary_basis', $r['source']);
    }

    public function test_seed_command_runs_dry_by_default(): void
    {
        $a = $this->employee();
        $this->uploaded($a, 2026, 10, 21000);

        $this->artisan('payroll:seed-salary-basis')->assertExitCode(0);
        $this->assertSame(0, PayrollSalaryBasis::count());
        $this->artisan('payroll:seed-salary-basis', ['--apply' => true])->assertExitCode(0);
        $this->assertSame(1, PayrollSalaryBasis::count());
    }
}
