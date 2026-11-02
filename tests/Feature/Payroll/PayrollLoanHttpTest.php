<?php

namespace Tests\Feature\Payroll;

use App\Models\Payroll\PayrollBatch;
use App\Models\Payroll\PayrollComponent;
use App\Models\Payroll\PayrollItem;
use App\Models\Payroll\PayrollLoan;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Payroll\Workbench\PayrollLoanService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class PayrollLoanHttpTest extends TestCase
{
    use RefreshDatabase;

    private function manager(): User
    {
        $role = Role::create(['name' => 'Loans '.uniqid()]);
        $role->permissions()->attach(Permission::firstOrCreate(['name' => 'payroll.loans.manage'], ['module' => 'Payroll', 'description' => 'm'])->id);
        $u = User::factory()->create(['account_type' => 'admin']);
        $u->roles()->attach($role->id);

        return $u;
    }

    private function employee(): User
    {
        return User::factory()->create(['name' => 'Baguio, Louege N.', 'emp_category' => 'Plantilla Teaching', 'account_type' => 'employee', 'status' => 'active']);
    }

    private function loan(User $u, string $code = 'GSIS_MPL', float $amort = 1000): PayrollLoan
    {
        return app(PayrollLoanService::class)->create($u, PayrollComponent::where('code', $code)->first(),
            ['lender' => 'GSIS', 'monthly_amortization' => $amort, 'start_period' => '2026-11-01'], null);
    }

    private function payload(User $u): array
    {
        return ['user_id' => $u->id, 'component_id' => PayrollComponent::where('code', 'GSIS_MPL')->value('id'), 'lender' => 'GSIS',
            'monthly_amortization' => 1500, 'start_period' => '2026-11-01', 'reference_no' => 'MPL-77'];
    }

    public function test_guests_and_users_without_permission_are_kept_out(): void
    {
        $this->get(route('payroll.loans.index'))->assertRedirect();
        $this->actingAs(User::factory()->create(['account_type' => 'admin']))->get(route('payroll.loans.index'))->assertForbidden();
    }

    public function test_a_manager_adds_a_loan_and_sees_it_listed_and_filtered(): void
    {
        $e = $this->employee();
        $m = $this->manager();

        $this->actingAs($m)->post(route('payroll.loans.store'), $this->payload($e))->assertRedirect()->assertSessionHas('success');
        $this->assertSame(1, PayrollLoan::count());

        $this->actingAs($m)->get(route('payroll.loans.index'))
            ->assertInertia(fn (Assert $a) => $a->component('Payroll/Loans/Index', false)->has('loans.data', 1)->has('components'));
        $this->actingAs($m)->get(route('payroll.loans.index', ['lender' => 'COOP']))
            ->assertInertia(fn (Assert $a) => $a->has('loans.data', 0));
        $this->actingAs($m)->get(route('payroll.loans.employee', $e))
            ->assertInertia(fn (Assert $a) => $a->component('Payroll/Loans/Show', false)->has('loans', 1));
    }

    public function test_a_non_loan_type_is_refused_with_a_message(): void
    {
        $e = $this->employee();
        $bad = ['component_id' => PayrollComponent::where('code', 'BASIC')->value('id')] + $this->payload($e);

        $this->actingAs($this->manager())->post(route('payroll.loans.store'), $bad)->assertSessionHas('error');
        $this->assertSame(0, PayrollLoan::count());
    }

    public function test_pause_and_cancel_need_a_reason(): void
    {
        $l = $this->loan($this->employee());
        $m = $this->manager();

        $this->actingAs($m)->post(route('payroll.loans.pause', $l), ['reason' => ''])->assertSessionHasErrors('reason');
        $this->actingAs($m)->post(route('payroll.loans.pause', $l), ['reason' => 'On leave'])->assertRedirect();
        $this->assertSame('paused', $l->fresh()->status);
        $this->actingAs($m)->post(route('payroll.loans.resume', $l), ['reason' => 'Back'])->assertRedirect();
        $this->actingAs($m)->post(route('payroll.loans.adjust', $l), ['amount' => 200, 'reason' => 'Lump sum'])->assertRedirect();
        $this->actingAs($m)->post(route('payroll.loans.cancel', $l), ['reason' => 'Paid off'])->assertRedirect();
        $this->assertSame('cancelled', $l->fresh()->status);
    }

    public function test_import_preview_returns_counts_and_writes_nothing(): void
    {
        $e = $this->employee();
        $batch = PayrollBatch::create(['payroll_no' => 'T-1', 'disbursement_type' => ['monthly_salary'], 'period_start' => '2026-10-01', 'period_end' => '2026-10-28', 'month' => 10, 'year' => 2026, 'uploaded_by' => $e->id]);
        PayrollItem::create(['batch_id' => $batch->id, 'month' => 10, 'year' => 2026, 'matched_user_id' => $e->id, 'basic_salary' => 20000, 'gsis_gfal' => 900]);
        $m = $this->manager();

        $this->actingAs($m)->postJson(route('payroll.loans.import'), ['year' => 2026, 'month' => 10, 'dry_run' => true])
            ->assertOk()->assertJsonPath('would_create', 1)->assertJsonPath('created', 0);
        $this->assertSame(0, PayrollLoan::count());

        $this->actingAs($m)->postJson(route('payroll.loans.import'), ['year' => 2026, 'month' => 10, 'dry_run' => false])->assertOk()->assertJsonPath('created', 1);
        $this->assertSame(1, PayrollLoan::count());
    }

    public function test_my_payslips_lists_only_my_own_loans(): void
    {
        $me = $this->employee();
        $other = $this->employee();
        $this->loan($me, 'GSIS_MPL', 1000);
        $this->loan($other, 'COOP', 555);

        $this->actingAs($me)->get(route('payroll.my-payslips.index'))
            ->assertInertia(fn (Assert $a) => $a->has('myLoans', 1)->where('myLoans.0.monthly_amortization', 1000));
    }
}
