<?php

namespace Tests\Feature\Payroll;

use App\Models\HR\EmployeeProfile;
use App\Models\HR\ServiceRecordEntry;
use App\Models\HR\DtrRecord;
use App\Models\Payroll\PayrollComponent;
use App\Models\Payroll\PayrollLineAmount;
use App\Models\Payroll\PayrollPeriod;
use App\Models\Payroll\PayrollPeriodLine;
use App\Models\Payroll\PayrollSalaryBasis;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Payroll\Workbench\PayrollComputeService;
use App\Services\Payroll\Workbench\PayrollFlagService;
use App\Services\Payroll\Workbench\PayrollPeriodService;
use App\Services\Payroll\Workbench\PayrollRosterService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Regression tests for the 2026-11-02 code-review findings on the Phase 1 workbench. */
class PayrollReviewFixesTest extends TestCase
{
    use RefreshDatabase;

    private function person(string $name = 'Baguio, Louege N.', float $rate = 24329, string $cat = 'Plantilla Non-Teaching'): User
    {
        $u = User::factory()->create(['name' => $name, 'emp_category' => $cat, 'account_type' => 'employee', 'status' => 'active']);
        PayrollSalaryBasis::create(['user_id' => $u->id, 'monthly_rate' => $rate, 'effective_from' => '2026-01-01', 'source' => 'manual']);

        return $u;
    }

    private function period(string $status = 'draft'): PayrollPeriod
    {
        return PayrollPeriod::create(['year' => 2026, 'month' => 11, 'payroll_no' => '2026-11-001', 'fund_cluster' => '01101101',
            'status' => $status, 'attendance_year' => 2026, 'attendance_month' => 10]);
    }

    private function comp(string $code): PayrollComponent
    {
        return PayrollComponent::where('code', $code)->firstOrFail();
    }

    private function line(PayrollPeriod $p, User $u): ?PayrollPeriodLine
    {
        return PayrollPeriodLine::where('period_id', $p->id)->where('user_id', $u->id)->first();
    }

    public function test_a_re_appointed_employee_with_an_old_separation_is_still_on_the_roster(): void
    {
        $u = $this->person();
        (new EmployeeProfile())->forceFill(['user_id' => $u->id, 'employment_type' => 'permanent', 'appointment_date' => '2026-03-01'])->save();
        ServiceRecordEntry::create(['user_id' => $u->id, 'service_from' => '2019-01-01', 'service_to' => '2024-06-30', 'position_title' => 'SST I',
            'separation_date' => '2024-06-30', 'separation_cause' => 'Resigned', 'status' => 'verified']);

        $names = app(PayrollRosterService::class)->forMonth(2026, 11)->map(fn ($r) => $r['user']->name)->all();
        $this->assertSame(['Baguio, Louege N.'], $names);
    }

    public function test_manually_added_employees_are_recomputed_on_refresh(): void
    {
        $p = $this->period();
        $this->person('Roster, Ron');
        $outsider = User::factory()->create(['name' => 'Outside, Olive', 'emp_category' => 'COS Teaching', 'status' => 'active']);
        PayrollSalaryBasis::create(['user_id' => $outsider->id, 'monthly_rate' => 18000, 'effective_from' => '2026-01-01', 'source' => 'manual']);
        app(PayrollComputeService::class)->compute($p);
        app(PayrollPeriodService::class)->addEmployee($p->fresh(), $outsider, 'Paid with plantilla', null);

        PayrollSalaryBasis::create(['user_id' => $outsider->id, 'monthly_rate' => 30000, 'effective_from' => '2026-11-01', 'source' => 'manual']);
        app(PayrollComputeService::class)->compute($p);

        $this->assertSame(30000.0, (float) $this->line($p, $outsider)->basic);
    }

    public function test_the_not_on_roster_flag_clears_when_the_employee_returns(): void
    {
        $p = $this->period();
        $u = $this->person();
        $svc = app(PayrollComputeService::class);
        $svc->compute($p);
        $this->line($p, $u)->amounts()->where('component_id', $this->comp('BIR')->id)->update(['amount' => 500, 'origin' => 'manual']);

        $u->update(['status' => 'inactive']);
        $svc->compute($p);
        $this->assertContains('not_on_roster', array_column($this->line($p, $u)->flags_json, 'code'));

        $u->update(['status' => 'active']);
        $svc->compute($p);
        $this->assertNotContains('not_on_roster', array_column($this->line($p, $u)->flags_json ?? [], 'code'));
    }

    public function test_a_failure_while_adding_an_employee_leaves_nothing_behind(): void
    {
        $p = $this->period();
        $u = $this->person();
        $this->app->bind(PayrollFlagService::class, fn () => new class extends PayrollFlagService {
            public function __construct()
            {
            }

            public function applyToPeriod(PayrollPeriod $period, ?int $userId = null): void
            {
                throw new \RuntimeException('boom');
            }
        });

        try {
            app(PayrollPeriodService::class)->addEmployee($p, $u, 'test', null);
            $this->fail('expected failure');
        } catch (\RuntimeException) {
            $this->assertTrue(true);
        }

        $this->assertNull($this->line($p, $u));
    }

    public function test_clearing_an_override_whose_rule_value_was_never_stored_recomputes_it(): void
    {
        $p = $this->period();
        $u = $this->person();
        app(PayrollComputeService::class)->compute($p);
        $a = PayrollLineAmount::where('line_id', $this->line($p, $u)->id)->where('component_id', $this->comp('PHIC')->id)->first();
        $a->update(['amount' => 100, 'origin' => 'override', 'auto_value' => null, 'note' => 'x']);

        app(PayrollPeriodService::class)->clearOverride($a->fresh(), null);

        $this->assertSame('608.22', $a->fresh()->amount);
        $this->assertSame('auto', $a->fresh()->origin);
    }

    public function test_amounts_of_inactive_components_are_left_out_of_the_totals(): void
    {
        $p = $this->period();
        $u = $this->person();
        app(PayrollComputeService::class)->compute($p);
        $line = $this->line($p, $u);
        $before = (float) $line->net;
        $ghost = PayrollComponent::create(['code' => 'GHOST', 'label' => 'Ghost', 'kind' => 'deduction', 'group' => 'Others', 'calc' => 'manual', 'sort_order' => 999, 'is_active' => false]);
        $line->amounts()->create(['component_id' => $ghost->id, 'amount' => 999, 'origin' => 'manual']);

        $line = app(PayrollComputeService::class)->recomputeTotals($line->fresh('amounts'));

        $this->assertSame($before, (float) $line->net);
    }

    public function test_a_failed_preview_leaves_the_period_object_untouched_and_reports_created_lines(): void
    {
        $p = $this->period();
        $this->person();

        $r = app(PayrollComputeService::class)->previewResult($p);

        $this->assertSame(1, $r['created']);
        $this->assertSame('draft', $p->status);
        $this->assertSame('draft', $p->fresh()->status);
        $this->assertSame(0, PayrollPeriodLine::count());
    }

    public function test_a_closed_period_gets_the_closed_message_not_a_reason_prompt(): void
    {
        $u = $this->person();
        DtrRecord::create(['user_id' => $u->id, 'work_date' => '2026-10-05', 'late_minutes' => 0, 'undertime_minutes' => 0, 'is_locked' => false]);
        $p = $this->period('closed');
        $role = Role::create(['name' => 'PW '.uniqid()]);
        foreach (['payroll.workbench.view', 'payroll.workbench.edit'] as $perm) {
            $role->permissions()->attach(Permission::firstOrCreate(['name' => $perm], ['module' => 'Payroll', 'description' => $perm])->id);
        }
        $user = User::factory()->create(['account_type' => 'admin']);
        $user->roles()->attach($role->id);

        $this->actingAs($user)->post(route('payroll.workbench.compute', $p), [])->assertSessionHas('error')->assertSessionHasNoErrors();
    }

    public function test_the_first_selectable_year_follows_the_go_live_config(): void
    {
        config(['payroll.go_live' => '2025-11']);
        $role = Role::create(['name' => 'PW '.uniqid()]);
        $role->permissions()->attach(Permission::firstOrCreate(['name' => 'payroll.workbench.edit'], ['module' => 'Payroll', 'description' => 'e'])->id);
        $user = User::factory()->create(['account_type' => 'admin']);
        $user->roles()->attach($role->id);

        $this->actingAs($user)->post(route('payroll.workbench.store'), ['year' => 2025, 'month' => 11])->assertSessionHasNoErrors();
        $this->assertSame(1, PayrollPeriod::where('year', 2025)->count());
    }
}
