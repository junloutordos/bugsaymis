<?php

namespace Tests\Feature\Payroll;

use App\Models\Payroll\PayrollBatch;
use App\Models\Payroll\PayrollComponent;
use App\Models\Payroll\PayrollItem;
use App\Models\Payroll\PayrollLineAmount;
use App\Models\Payroll\PayrollLoan;
use App\Models\Payroll\PayrollPeriod;
use App\Models\Payroll\PayrollPeriodLine;
use App\Models\Payroll\PayrollSalaryBasis;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\DigitalSignatureService;
use App\Services\Payroll\Workbench\PayrollCertificationException;
use App\Services\Payroll\Workbench\PayrollCertificationService;
use App\Services\Payroll\Workbench\PayrollComputeService;
use App\Services\Payroll\Workbench\PayrollLoanException;
use App\Services\Payroll\Workbench\PayrollLoanService;
use App\Services\Payroll\Workbench\PayrollPeriodService;
use App\Services\Payroll\Workbench\PayrollReleaseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Regression tests for the 2026-11-02 code-review findings on Phase 2 (loans, certification, release). */
class PayrollPhase2ReviewTest extends TestCase
{
    use RefreshDatabase;

    private const POSITIONS = ['A1' => 'AO-V/HRMO Designate', 'A2' => 'SAO', 'B' => 'Accountant II', 'C' => 'Director III', 'D' => 'Admin. Officer III/Cashier II'];

    private function employee(string $name = 'Baguio, Louege N.'): User
    {
        $u = User::factory()->create(['name' => $name, 'emp_category' => 'Plantilla Non-Teaching', 'account_type' => 'employee', 'status' => 'active', 'position' => 'SRA']);
        PayrollSalaryBasis::create(['user_id' => $u->id, 'monthly_rate' => 24329, 'effective_from' => '2026-01-01', 'source' => 'manual']);

        return $u;
    }

    private function computed(): PayrollPeriod
    {
        $p = PayrollPeriod::create(['year' => 2026, 'month' => 11, 'payroll_no' => '2026-11-001', 'fund_cluster' => '01101101', 'status' => 'draft', 'attendance_year' => 2026, 'attendance_month' => 10]);
        app(PayrollComputeService::class)->compute($p);

        return $p->fresh();
    }

    private function holders(): array
    {
        $out = [];
        foreach (self::POSITIONS as $code => $position) {
            $u = User::factory()->create(['name' => "Holder {$code}", 'position' => $position, 'status' => 'active', 'emp_category' => 'COS Non Teaching', 'account_type' => 'employee']);
            app(DigitalSignatureService::class)->setPin($u, '123456');
            $out[$code] = $u;
        }

        return $out;
    }

    private function loan(User $u, array $data = [], string $code = 'GSIS_MPL'): PayrollLoan
    {
        return app(PayrollLoanService::class)->create($u, PayrollComponent::where('code', $code)->first(), $data + ['lender' => 'GSIS', 'monthly_amortization' => 1000, 'start_period' => '2026-11-01'], null);
    }

    public function test_release_refuses_to_overwrite_payslips_from_another_batch(): void
    {
        $u = $this->employee();
        $other = PayrollBatch::create(['payroll_no' => 'CASHIER-1', 'disbursement_type' => ['monthly_salary'], 'period_start' => '2026-11-01', 'period_end' => '2026-11-30', 'month' => 11, 'year' => 2026, 'uploaded_by' => $u->id]);
        $item = PayrollItem::create(['batch_id' => $other->id, 'month' => 11, 'year' => 2026, 'matched_user_id' => $u->id, 'basic_salary' => 1, 'net_pay' => 1]);
        $p = $this->computed();
        $p->update(['status' => 'paid']);

        try {
            app(PayrollReleaseService::class)->release($p->fresh(), null);
            $this->fail('overwrote the cashier payslip');
        } catch (PayrollCertificationException $e) {
            $this->assertStringContainsString('Baguio', $e->getMessage());
        }

        $this->assertSame('1.00', $item->fresh()->net_pay);
        $this->assertSame($other->id, $item->fresh()->batch_id);
        $this->assertSame('paid', $p->fresh()->status);
    }

    public function test_an_accountant_with_only_certify_can_reopen(): void
    {
        $h = $this->holders();
        $this->employee();
        $p = $this->computed();
        app(PayrollCertificationService::class)->submit($p, null);
        $role = Role::create(['name' => 'Acct '.uniqid()]);
        $role->permissions()->attach(Permission::firstOrCreate(['name' => 'payroll.certify'], ['module' => 'Payroll', 'description' => 'c'])->id);
        $h['B']->roles()->attach($role->id);

        $this->actingAs($h['B'])->post(route('payroll.workbench.reopen', $p), ['reason' => 'BIR amount was wrong'])->assertRedirect()->assertSessionHas('success');
        $this->assertSame('computed', $p->fresh()->status);
    }

    public function test_a_stale_period_object_cannot_submit_twice(): void
    {
        $this->holders();
        $this->employee();
        $p = $this->computed();
        $stale = $p->fresh();

        app(PayrollCertificationService::class)->submit($p, null);

        $this->expectException(PayrollCertificationException::class);
        app(PayrollCertificationService::class)->submit($stale, null);
    }

    public function test_a_completed_or_cancelled_loan_cannot_be_edited_and_dates_must_make_sense(): void
    {
        $svc = app(PayrollLoanService::class);
        $u = $this->employee();
        $done = $this->loan($u, ['opening_balance' => 100]);
        $svc->adjust($done, 100, 'Paid off', null);
        $this->assertSame('completed', $done->fresh()->status);

        $this->expectException(PayrollLoanException::class);
        $svc->update($done->fresh(), ['monthly_amortization' => 500], 'Edit after completion', null);
    }

    public function test_an_end_month_before_the_start_month_is_refused(): void
    {
        $this->expectException(PayrollLoanException::class);
        app(PayrollLoanService::class)->update($this->loan($this->employee()), ['end_period' => '2026-01-01'], 'Typo', null);
    }

    public function test_a_negative_adjustment_reactivates_a_completed_loan(): void
    {
        $svc = app(PayrollLoanService::class);
        $l = $this->loan($this->employee(), ['opening_balance' => 100]);
        $svc->adjust($l, 100, 'Paid off', null);

        $svc->adjust($l->fresh(), -40, 'Payment was reversed', null);

        $this->assertSame('40.00', $l->fresh()->balance);
        $this->assertSame('active', $l->fresh()->status);
    }

    public function test_adjusting_a_cancelled_loan_is_refused(): void
    {
        $svc = app(PayrollLoanService::class);
        $l = $this->loan($this->employee(), ['opening_balance' => 500]);
        $svc->cancel($l, 'Not needed', null);

        $this->expectException(PayrollLoanException::class);
        $svc->adjust($l->fresh(), 50, 'x', null);
    }

    public function test_a_loan_with_money_left_at_its_end_month_stays_active_and_is_not_silently_completed(): void
    {
        $u = $this->employee();
        $l = $this->loan($u, ['opening_balance' => 1500, 'end_period' => '2026-11-01']);
        $p = $this->computed();
        $p->update(['status' => 'paid']);

        app(PayrollLoanService::class)->postPeriod($p->fresh(), null);

        $this->assertSame('500.00', $l->fresh()->balance);
        $this->assertSame('active', $l->fresh()->status);
    }

    public function test_serials_stay_unique_and_contiguous_with_manual_adds_and_stale_lines(): void
    {
        foreach (['Abad, A', 'Cruz, C', 'Dela, D'] as $n) {
            $this->employee($n);
        }
        $p = $this->computed();
        $outsider = User::factory()->create(['name' => 'Outside, Olive', 'emp_category' => 'COS Teaching', 'status' => 'active']);
        PayrollSalaryBasis::create(['user_id' => $outsider->id, 'monthly_rate' => 18000, 'effective_from' => '2026-01-01', 'source' => 'manual']);
        app(PayrollPeriodService::class)->addEmployee($p->fresh(), $outsider, 'Paid with plantilla', null);

        $stale = User::where('name', 'Cruz, C')->first();
        PayrollLineAmount::where('line_id', PayrollPeriodLine::where('user_id', $stale->id)->value('id'))
            ->where('component_id', PayrollComponent::where('code', 'BIR')->value('id'))->update(['amount' => 100, 'origin' => 'manual']);
        $stale->update(['status' => 'inactive']);

        app(PayrollComputeService::class)->compute($p->fresh());

        $serials = PayrollPeriodLine::where('period_id', $p->id)->orderBy('serial')->pluck('serial')->all();
        $this->assertSame(range(1, count($serials)), $serials);
    }

    public function test_the_scan_body_has_a_length_limit(): void
    {
        $role = Role::create(['name' => 'PS '.uniqid()]);
        $role->permissions()->attach(Permission::firstOrCreate(['name' => 'payroll.workbench.edit'], ['module' => 'Payroll', 'description' => 'e'])->id);
        $role->permissions()->attach(Permission::firstOrCreate(['name' => 'payroll.workbench.view'], ['module' => 'Payroll', 'description' => 'v'])->id);
        $u = User::factory()->create(['account_type' => 'admin']);
        $u->roles()->attach($role->id);
        $this->employee();
        $p = $this->computed();

        $this->actingAs($u)->postJson(route('payroll.workbench.scan.store', $p), ['file_base64' => str_repeat('A', 15_000_000), 'filename' => 'x.pdf'])
            ->assertStatus(422)->assertJsonValidationErrors('file_base64');
    }
}
