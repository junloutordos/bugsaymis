<?php

namespace Tests\Feature\Payroll;

use App\Models\AuditLog;
use App\Models\HR\DtrRecord;
use App\Models\Payroll\PayrollComponent;
use App\Models\Payroll\PayrollPeriod;
use App\Models\Payroll\PayrollPeriodLine;
use App\Models\Payroll\PayrollSalaryBasis;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Payroll\Workbench\PayrollComputeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class PayrollWorkbenchHttpTest extends TestCase
{
    use RefreshDatabase;

    private function userWith(array $perms): User
    {
        $role = Role::create(['name' => 'Payroll Test '.uniqid()]);
        foreach ($perms as $p) {
            $role->permissions()->attach(Permission::firstOrCreate(['name' => $p], ['module' => 'Payroll', 'description' => $p])->id);
        }
        $user = User::factory()->create(['account_type' => 'admin']);
        $user->roles()->attach($role->id);

        return $user;
    }

    private function editor(): User
    {
        return $this->userWith(['payroll.workbench.view', 'payroll.workbench.edit']);
    }

    private function employee(float $rate = 24329): User
    {
        $u = User::factory()->create(['name' => 'Baguio, Louege N.', 'emp_category' => 'Plantilla Non-Teaching', 'account_type' => 'employee', 'status' => 'active']);
        PayrollSalaryBasis::create(['user_id' => $u->id, 'monthly_rate' => $rate, 'effective_from' => '2026-01-01', 'source' => 'manual']);

        return $u;
    }

    private function period(string $status = 'draft'): PayrollPeriod
    {
        return PayrollPeriod::create(['year' => 2026, 'month' => 11, 'payroll_no' => '2026-11-001', 'fund_cluster' => '01101101',
            'status' => $status, 'attendance_year' => 2026, 'attendance_month' => 10]);
    }

    private function cell(PayrollPeriodLine $l, string $code): int
    {
        return PayrollComponent::where('code', $code)->value('id');
    }

    public function test_guests_are_redirected_and_users_without_permission_are_forbidden(): void
    {
        $this->get(route('payroll.workbench.index'))->assertRedirect();
        $this->actingAs($this->userWith([]))->get(route('payroll.workbench.index'))->assertForbidden();
    }

    public function test_an_editor_starts_a_period_and_lands_on_it(): void
    {
        $r = $this->actingAs($this->editor())->post(route('payroll.workbench.store'), ['year' => 2026, 'month' => 11]);

        $p = PayrollPeriod::firstOrFail();
        $r->assertRedirect(route('payroll.workbench.show', $p));
        $this->assertSame('2026-11-001', $p->payroll_no);
    }

    public function test_a_month_before_go_live_is_refused_with_a_message(): void
    {
        $this->actingAs($this->editor())->post(route('payroll.workbench.store'), ['year' => 2026, 'month' => 10])
            ->assertSessionHas('error');
        $this->assertSame(0, PayrollPeriod::count());
    }

    public function test_the_home_and_period_pages_render_with_their_props(): void
    {
        $this->employee();
        $p = $this->period();
        app(PayrollComputeService::class)->compute($p);
        $viewer = $this->userWith(['payroll.workbench.view']);

        $this->actingAs($viewer)->get(route('payroll.workbench.index'))
            ->assertInertia(fn (Assert $a) => $a->component('Payroll/Workbench/Index', false)->has('periods', 1)->where('canEdit', false));

        $this->actingAs($viewer)->get(route('payroll.workbench.show', $p))
            ->assertInertia(fn (Assert $a) => $a->component('Payroll/Workbench/Period', false)
                ->where('period.payroll_no', '2026-11-001')
                ->has('lines', 1)
                ->has('components')
                ->has('gate')
                ->where('canEdit', false));
    }

    public function test_compute_needs_an_override_reason_when_the_gate_fails(): void
    {
        $u = $this->employee();
        DtrRecord::create(['user_id' => $u->id, 'work_date' => '2026-10-05', 'late_minutes' => 0, 'undertime_minutes' => 0, 'is_locked' => false]);
        $p = $this->period();
        $editor = $this->editor();

        $this->actingAs($editor)->postJson(route('payroll.workbench.compute', $p), [])->assertStatus(422)->assertJsonValidationErrors('override_reason');
        $this->assertSame('draft', $p->fresh()->status);

        $this->actingAs($editor)->post(route('payroll.workbench.compute', $p), ['override_reason' => 'HR confirmed the DTR is final'])->assertRedirect();
        $this->assertSame('computed', $p->fresh()->status);
        $this->assertSame(1, AuditLog::where('action', 'payroll_computed')->count());
    }

    public function test_compute_preview_returns_the_diff_without_writing(): void
    {
        $u = $this->employee();
        $p = $this->period();
        app(PayrollComputeService::class)->compute($p);
        PayrollSalaryBasis::create(['user_id' => $u->id, 'monthly_rate' => 30000, 'effective_from' => '2026-11-01', 'source' => 'manual']);

        $r = $this->actingAs($this->editor())->postJson(route('payroll.workbench.compute', $p), ['preview' => true]);
        $r->assertOk()->assertJsonPath('gate.ok', true);
        $this->assertContains('PHIC', array_column($r->json('diffs'), 'code'));
        $this->assertSame('608.22', PayrollPeriodLine::first()->amounts()->where('component_id', $this->cell(PayrollPeriodLine::first(), 'PHIC'))->value('amount'));
    }

    public function test_editing_cells_needs_a_note_only_for_rule_based_ones_and_edit_permission(): void
    {
        $this->employee();
        $p = $this->period();
        app(PayrollComputeService::class)->compute($p);
        $line = PayrollPeriodLine::firstOrFail();
        $gsis = PayrollComponent::where('code', 'GSIS_RLIP')->firstOrFail();
        $bir  = PayrollComponent::where('code', 'BIR')->firstOrFail();
        $editor = $this->editor();

        $this->actingAs($editor)->patchJson(route('payroll.workbench.amount', [$line, $gsis]), ['amount' => 2000])->assertStatus(422);
        $this->actingAs($editor)->patchJson(route('payroll.workbench.amount', [$line, $gsis]), ['amount' => 2000, 'note' => 'per GSIS statement'])
            ->assertOk()->assertJsonPath('line.amounts.GSIS_RLIP.origin', 'override');
        $this->actingAs($editor)->patchJson(route('payroll.workbench.amount', [$line, $bir]), ['amount' => 3060.73])
            ->assertOk()->assertJsonPath('line.amounts.BIR.origin', 'manual');

        $this->actingAs($this->userWith(['payroll.workbench.view']))
            ->patchJson(route('payroll.workbench.amount', [$line, $bir]), ['amount' => 1])->assertForbidden();
    }

    public function test_salary_basis_needs_its_own_permission_and_a_reason(): void
    {
        $u = $this->employee();
        $payload = ['user_id' => $u->id, 'monthly_rate' => 26000, 'effective_from' => '2026-11-01', 'reason' => 'Step increment'];

        $this->actingAs($this->editor())->post(route('payroll.salary-basis.store'), $payload)->assertForbidden();

        $admin = $this->userWith(['payroll.salary_basis.manage']);
        $this->actingAs($admin)->post(route('payroll.salary-basis.store'), array_merge($payload, ['reason' => '']))->assertSessionHasErrors('reason');
        $this->actingAs($admin)->post(route('payroll.salary-basis.store'), $payload)->assertRedirect();
        $this->assertSame('26000.00', PayrollSalaryBasis::where('user_id', $u->id)->orderByDesc('id')->value('monthly_rate'));
    }
}
