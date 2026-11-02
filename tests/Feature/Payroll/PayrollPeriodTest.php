<?php

namespace Tests\Feature\Payroll;

use App\Models\AuditLog;
use App\Models\Payroll\PayrollComponent;
use App\Models\Payroll\PayrollLineAmount;
use App\Models\Payroll\PayrollPeriod;
use App\Models\Payroll\PayrollPeriodLine;
use App\Models\Payroll\PayrollSalaryBasis;
use App\Models\User;
use App\Services\Payroll\Workbench\PayrollComputeService;
use App\Services\Payroll\Workbench\PayrollPeriodException;
use App\Services\Payroll\Workbench\PayrollPeriodService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PayrollPeriodTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actor = User::factory()->create();
    }

    private function svc(): PayrollPeriodService
    {
        return app(PayrollPeriodService::class);
    }

    private function person(float $rate = 24329, string $name = 'Baguio, Louege N.'): User
    {
        $u = User::factory()->create(['name' => $name, 'emp_category' => 'Plantilla Non-Teaching', 'account_type' => 'employee', 'status' => 'active']);
        PayrollSalaryBasis::create(['user_id' => $u->id, 'monthly_rate' => $rate, 'effective_from' => '2026-01-01', 'source' => 'manual']);

        return $u;
    }

    private function computed(User $u): array
    {
        $p = $this->svc()->create(2026, 11, $this->actor->id);
        app(PayrollComputeService::class)->compute($p);

        return [$p, PayrollPeriodLine::where('period_id', $p->id)->where('user_id', $u->id)->first()];
    }

    private function comp(string $code): PayrollComponent
    {
        return PayrollComponent::where('code', $code)->firstOrFail();
    }

    private function amount(PayrollPeriodLine $l, string $code): PayrollLineAmount
    {
        return PayrollLineAmount::where('line_id', $l->id)->where('component_id', $this->comp($code)->id)->firstOrFail();
    }

    public function test_create_numbers_the_payroll_and_sets_the_attendance_month(): void
    {
        $nov = $this->svc()->create(2026, 11, $this->actor->id);
        $dec = $this->svc()->create(2026, 12, $this->actor->id);

        $this->assertSame('2026-11-001', $nov->payroll_no);
        $this->assertSame('2026-12-002', $dec->payroll_no);
        $this->assertSame([2026, 10], [$nov->attendance_year, $nov->attendance_month]);
        $this->assertSame('01101101', $nov->fund_cluster);
        $this->assertSame('draft', $nov->status);
        $this->assertSame(1, AuditLog::where('action', 'payroll_period_created')->where('auditable_id', $nov->id)->count());
    }

    public function test_months_before_go_live_and_duplicates_are_rejected(): void
    {
        $this->expectException(PayrollPeriodException::class);
        $this->svc()->create(2026, 10, $this->actor->id);
    }

    public function test_a_second_period_for_the_same_month_is_rejected(): void
    {
        $this->svc()->create(2026, 11, $this->actor->id);
        $this->expectException(PayrollPeriodException::class);
        $this->svc()->create(2026, 11, $this->actor->id);
    }

    public function test_overriding_a_rule_cell_needs_a_note_and_keeps_the_auto_value(): void
    {
        [$p, $l] = $this->computed($this->person());
        try {
            $this->svc()->setAmount($l, $this->comp('GSIS_RLIP'), 2000, '  ', $this->actor->id);
            $this->fail('override without note accepted');
        } catch (PayrollPeriodException) {
            $this->assertTrue(true);
        }

        $this->svc()->setAmount($l, $this->comp('GSIS_RLIP'), 2000, 'GSIS adjusted per statement', $this->actor->id);
        $a = $this->amount($l, 'GSIS_RLIP');
        $this->assertSame('override', $a->origin);
        $this->assertSame('2189.61', $a->auto_value);
        $this->assertSame('2000.00', $a->amount);
        $this->assertSame(2997.83 - 189.61, (float) $l->fresh()->total_deductions);
        $this->assertArrayHasKey('has_override', array_column($l->fresh()->flags_json, 'severity', 'code'));
        $this->assertSame(1, AuditLog::where('action', 'payroll_amount_set')->count());
    }

    public function test_hand_entry_cells_are_manual_and_need_no_note(): void
    {
        [$p, $l] = $this->computed($this->person());
        $this->svc()->setAmount($l, $this->comp('BIR'), 3060.73, '', $this->actor->id);
        $this->assertSame('manual', $this->amount($l, 'BIR')->origin);
        $this->assertSame(3060.73, (float) $this->amount($l, 'BIR')->amount);
    }

    public function test_clearing_an_override_restores_the_rule_value(): void
    {
        [$p, $l] = $this->computed($this->person());
        $this->svc()->setAmount($l, $this->comp('PHIC'), 100, 'test', $this->actor->id);
        $this->svc()->clearOverride($this->amount($l, 'PHIC'), $this->actor->id);

        $a = $this->amount($l, 'PHIC');
        $this->assertSame('auto', $a->origin);
        $this->assertSame('608.22', $a->amount);
        $this->assertNull($a->auto_value);
        $this->assertSame(2997.83, (float) $l->fresh()->total_deductions);
    }

    public function test_a_closed_period_cannot_be_edited(): void
    {
        [$p, $l] = $this->computed($this->person());
        $p->update(['status' => 'closed']);
        $this->expectException(PayrollPeriodException::class);
        $this->svc()->setAmount($l, $this->comp('BIR'), 1, '', $this->actor->id);
    }

    public function test_the_days_override_changes_basic_and_survives_a_recompute(): void
    {
        [$p, $l] = $this->computed($this->person(21000));
        $this->svc()->setDaysEmployed($l, 10, 'Started 17 Nov per appointment', $this->actor->id);

        $this->assertSame(10000.0, (float) $l->fresh()->basic);
        app(PayrollComputeService::class)->compute($p);
        $this->assertSame(10000.0, (float) $l->fresh()->basic);
        $this->assertSame(1, AuditLog::where('action', 'payroll_days_set')->count());
    }

    public function test_manual_add_and_remove_survive_a_recompute_and_are_audited(): void
    {
        $roster = $this->person(20000, 'Roster, Ron');
        [$p, $line] = $this->computed($roster);

        $outsider = User::factory()->create(['name' => 'Outside, Olive', 'emp_category' => 'COS Teaching', 'status' => 'active']);
        PayrollSalaryBasis::create(['user_id' => $outsider->id, 'monthly_rate' => 18000, 'effective_from' => '2026-01-01', 'source' => 'manual']);
        $added = $this->svc()->addEmployee($p, $outsider, 'Paid with the plantilla payroll this month', $this->actor->id);
        $this->assertTrue($added->is_manual_add);

        $this->svc()->removeEmployee($line, 'On leave without pay all month', $this->actor->id);
        app(PayrollComputeService::class)->compute($p);

        $this->assertSame(1, PayrollPeriodLine::where('period_id', $p->id)->where('user_id', $outsider->id)->count());
        $this->assertSame(0, PayrollPeriodLine::where('period_id', $p->id)->where('user_id', $roster->id)->count());
        $this->assertSame(1, AuditLog::where('action', 'payroll_employee_added')->count());
        $this->assertSame(1, AuditLog::where('action', 'payroll_employee_removed')->count());

        $this->svc()->addEmployee($p, $roster, 'Back on payroll', $this->actor->id);
        $this->assertSame(1, PayrollPeriodLine::where('period_id', $p->id)->where('user_id', $roster->id)->count());
    }

    public function test_meta_can_be_updated_with_unique_payroll_numbers(): void
    {
        $p = $this->svc()->create(2026, 11, $this->actor->id);
        $p = $this->svc()->updateMeta($p, ['payroll_no' => '2026-11-010', 'ors_burs_no' => '01-2026-11', 'jev_no' => 'J-1'], $this->actor->id);
        $this->assertSame('2026-11-010', $p->payroll_no);
        $this->assertSame('01-2026-11', $p->ors_burs_no);
    }
}
