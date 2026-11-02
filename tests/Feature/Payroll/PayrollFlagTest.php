<?php

namespace Tests\Feature\Payroll;

use App\Models\HR\DtrRecord;
use App\Models\HR\EmployeeProfile;
use App\Models\HR\LeaveTardinessDeduction;
use App\Models\Payroll\PayrollComponent;
use App\Models\Payroll\PayrollPeriod;
use App\Models\Payroll\PayrollPeriodLine;
use App\Models\Payroll\PayrollSalaryBasis;
use App\Models\User;
use App\Services\Payroll\Workbench\PayrollComputeService;
use App\Services\Payroll\Workbench\PayrollFlagService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PayrollFlagTest extends TestCase
{
    use RefreshDatabase;

    private function period(int $month = 11): PayrollPeriod
    {
        return PayrollPeriod::create(['year' => 2026, 'month' => $month, 'payroll_no' => "2026-{$month}-001", 'fund_cluster' => '01101101',
            'status' => 'draft', 'attendance_year' => 2026, 'attendance_month' => $month - 1]);
    }

    private function person(float $rate = 24000): User
    {
        $u = User::factory()->create(['emp_category' => 'Plantilla Teaching', 'account_type' => 'employee', 'status' => 'active']);
        if ($rate > 0) {
            PayrollSalaryBasis::create(['user_id' => $u->id, 'monthly_rate' => $rate, 'effective_from' => '2026-01-01', 'source' => 'manual']);
        }

        return $u;
    }

    private function flags(PayrollPeriod $p, User $u): array
    {
        $line = PayrollPeriodLine::where('period_id', $p->id)->where('user_id', $u->id)->firstOrFail();

        return array_column($line->flags_json ?? [], 'severity', 'code');
    }

    private function doCompute(PayrollPeriod $p): void
    {
        app(PayrollComputeService::class)->compute($p);
    }

    public function test_missing_salary_is_an_error(): void
    {
        $p = $this->period();
        $u = $this->person(0);
        $this->doCompute($p);
        $this->assertSame('error', $this->flags($p, $u)['missing_salary']);
    }

    public function test_negative_net_is_an_error_and_low_net_a_warning(): void
    {
        $p = $this->period();
        $neg = $this->person(10000);
        $low = $this->person(10000);
        $this->doCompute($p);

        $set = function (User $u, float $bir) use ($p) {
            $line = PayrollPeriodLine::where('period_id', $p->id)->where('user_id', $u->id)->first();
            $line->amounts()->where('component_id', PayrollComponent::where('code', 'BIR')->value('id'))->update(['amount' => $bir, 'origin' => 'manual']);
            app(PayrollComputeService::class)->recomputeTotals($line);
        };
        $set($neg, 50000);                       // gross 12000, deductions 51350 -> net < 0
        $set($low, 8500);                        // deductions 9850 -> net 2150 (< 25% of 12000)
        app(PayrollFlagService::class)->applyToPeriod($p);

        $this->assertSame('error', $this->flags($p, $neg)['negative_net']);
        $f = $this->flags($p, $low);
        $this->assertSame('warn', $f['low_net']);
        $this->assertArrayNotHasKey('negative_net', $f);
    }

    public function test_override_cells_and_hires_are_info_flags(): void
    {
        $p = $this->period();
        $hire = $this->person(21000);
        (new EmployeeProfile())->forceFill(['user_id' => $hire->id, 'employment_type' => 'permanent', 'appointment_date' => '2026-11-17'])->save();
        $this->doCompute($p);

        $line = PayrollPeriodLine::where('user_id', $hire->id)->first();
        $line->amounts()->where('component_id', PayrollComponent::where('code', 'PHIC')->value('id'))->update(['origin' => 'override']);
        app(PayrollFlagService::class)->applyToPeriod($p);

        $f = $this->flags($p, $hire);
        $this->assertSame('info', $f['new_hire']);
        $this->assertSame('info', $f['has_override']);
    }

    public function test_unposted_lates_are_flagged_only_when_there_are_minutes(): void
    {
        $p = $this->period();
        $with = $this->person();
        $without = $this->person();
        DtrRecord::create(['user_id' => $with->id, 'work_date' => '2026-10-05', 'late_minutes' => 12, 'undertime_minutes' => 0, 'is_locked' => true]);
        LeaveTardinessDeduction::create(['user_id' => $with->id, 'year' => 2026, 'month' => 10, 'revision' => 1, 'basis' => 'salary', 'status' => 'draft']);
        $this->doCompute($p);

        $this->assertSame('warn', $this->flags($p, $with)['lates_not_posted']);
        $this->assertArrayNotHasKey('lates_not_posted', $this->flags($p, $without));
    }

    public function test_net_change_vs_last_month_flags_only_above_the_threshold(): void
    {
        $oct = $this->period(10);
        $nov = $this->period(11);
        $a = $this->person(20000);
        $b = $this->person(20000);

        foreach ([$a, $b] as $u) {
            PayrollPeriodLine::create(['period_id' => $oct->id, 'user_id' => $u->id, 'serial' => 1, 'section' => 'FACULTY', 'name' => 'x', 'net' => 17000]);
        }
        $this->doCompute($nov);                                  // both nets ~ 17,xxx
        $lineA = PayrollPeriodLine::where('period_id', $nov->id)->where('user_id', $a->id)->first();
        $lineB = PayrollPeriodLine::where('period_id', $nov->id)->where('user_id', $b->id)->first();

        $svc = app(PayrollFlagService::class);
        $prev = fn ($net) => new PayrollPeriodLine(['net' => $net]);

        $lineA->net = 17000 * 1.15;                        // exactly 15% -> no flag
        $lineB->net = 17000 * 1.16;                        // above -> flag
        $this->assertNotContains('net_change', array_column($svc->forLine($lineA, $prev(17000)), 'code'));
        $this->assertContains('net_change', array_column($svc->forLine($lineB, $prev(17000)), 'code'));
        $this->assertNotContains('net_change', array_column($svc->forLine($lineB, null), 'code'));
    }

    public function test_not_on_roster_flag_set_by_compute_survives_the_flag_pass(): void
    {
        $p = $this->period();
        $u = $this->person();
        $this->doCompute($p);
        $line = PayrollPeriodLine::where('user_id', $u->id)->first();
        $line->amounts()->where('component_id', PayrollComponent::where('code', 'BIR')->value('id'))->update(['amount' => 500, 'origin' => 'manual']);
        $u->update(['status' => 'inactive']);
        $this->doCompute($p);

        $this->assertArrayHasKey('not_on_roster', $this->flags($p, $u));
    }
}
