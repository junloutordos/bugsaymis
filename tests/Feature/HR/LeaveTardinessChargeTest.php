<?php

namespace Tests\Feature\HR;

use App\Models\Division;
use App\Models\HR\DtrRecord;
use App\Models\HR\LeaveCredit;
use App\Models\HR\LeaveCreditTransaction;
use App\Models\HR\LeaveType;
use App\Models\Payroll\PayrollBatch;
use App\Models\Payroll\PayrollItem;
use App\Models\User;
use App\Services\HR\LeaveTardinessService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LeaveTardinessChargeTest extends TestCase
{
    use RefreshDatabase;

    private LeaveType $vl;
    private LeaveType $sl;

    protected function setUp(): void
    {
        parent::setUp();
        config(['leave_tardiness.first_month' => '2026-09']);

        foreach ([['VL', 'Vacation Leave', 1], ['SL', 'Sick Leave', 2]] as [$code, $name, $sort]) {
            $type = LeaveType::create([
                'code' => $code, 'name' => $name, 'is_creditable' => true, 'is_deductible' => true,
                'requires_approval' => true, 'with_pay' => true, 'is_active' => true, 'sort_order' => $sort,
            ]);
            $code === 'VL' ? $this->vl = $type : $this->sl = $type;
        }
    }

    private function service(): LeaveTardinessService
    {
        return app(LeaveTardinessService::class);
    }

    private function employee(string $category = 'Plantilla Non-Teaching'): User
    {
        return User::factory()->create(['emp_category' => $category, 'account_type' => 'employee', 'status' => 'active']);
    }

    private function dtr(User $user, string $date, float $late, float $undertime = 0): void
    {
        DtrRecord::create(['user_id' => $user->id, 'work_date' => $date, 'late_minutes' => $late, 'undertime_minutes' => $undertime, 'is_locked' => true]);
    }

    /** Three late days totalling 245 minutes (100 + 90 + 15 + 40) → CSC 0.510 day. */
    private function lates245(User $user): void
    {
        $this->dtr($user, '2026-09-01', 100);
        $this->dtr($user, '2026-09-02', 90, 15);
        $this->dtr($user, '2026-09-03', 0, 40);
    }

    private function credit(User $user, LeaveType $type, float $earned): void
    {
        LeaveCredit::create(['user_id' => $user->id, 'leave_type_id' => $type->id, 'year' => 2026, 'earned' => $earned]);
    }

    private function payrollItem(User $user, int $year, int $month, float $basic): void
    {
        $batch = PayrollBatch::create([
            'payroll_no' => 'T-'.uniqid(), 'disbursement_type' => ['monthly_salary'], 'period_start' => "{$year}-{$month}-01", 'period_end' => "{$year}-{$month}-28",
            'month' => $month, 'year' => $year, 'uploaded_by' => User::factory()->create()->id,
        ]);
        PayrollItem::create(['batch_id' => $batch->id, 'month' => $month, 'year' => $year, 'matched_user_id' => $user->id, 'basic_salary' => $basic]);
    }

    public function test_track_a_fully_covered_by_vl(): void
    {
        $user = $this->employee();
        $this->credit($user, $this->vl, 5);
        $this->lates245($user);

        $d = $this->service()->prepareFor($user, 2026, 9);

        $this->assertSame(245, (int) $d->chargeable_minutes_vl);
        $this->assertSame(2, (int) $d->days_late);
        $this->assertEquals(0.510, (float) $d->day_equivalent);
        $this->assertEquals(0.510, (float) $d->charged_vl);
        $this->assertEquals(0.0, (float) $d->lwop_days);
        $this->assertEquals(0.0, (float) $d->salary_deduction_amount);
    }

    public function test_track_a_shortfall_becomes_lwop_pesos_at_monthly_salary_over_22(): void
    {
        $user = $this->employee();
        $this->credit($user, $this->vl, 0.3);
        $this->payrollItem($user, 2026, 8, 22000);
        $this->lates245($user);

        $d = $this->service()->prepareFor($user, 2026, 9);

        $this->assertEquals(0.300, (float) $d->charged_vl);
        $this->assertEquals(0.210, (float) $d->lwop_days);
        $this->assertEquals(22000.00, (float) $d->monthly_salary);
        $this->assertSame('payroll_upload', $d->salary_source);
        $this->assertSame('2026-08', $d->salary_source_ref);
        $this->assertEquals(1000.00, (float) $d->daily_rate);
        $this->assertEquals(210.00, (float) $d->salary_deduction_amount);
    }

    public function test_shortfall_without_any_salary_leaves_the_amount_at_zero(): void
    {
        $user = $this->employee();
        $this->credit($user, $this->vl, 0.3);
        $this->lates245($user);

        $d = $this->service()->prepareFor($user, 2026, 9);

        $this->assertEquals(0.210, (float) $d->lwop_days);
        $this->assertNull($d->monthly_salary);
        $this->assertNull($d->salary_source);
        $this->assertEquals(0.0, (float) $d->salary_deduction_amount);
    }

    public function test_track_b_is_all_salary_and_touches_no_credits(): void
    {
        $user = $this->employee('Plantilla Teaching');
        $this->payrollItem($user, 2026, 8, 33000);
        $this->lates245($user);

        $d = $this->service()->prepareFor($user, 2026, 9);

        $this->assertSame('salary', $d->basis);
        $this->assertEquals(0.0, (float) $d->charged_vl);
        $this->assertEquals(0.510, (float) $d->lwop_days);
        $this->assertEquals(1500.00, (float) $d->daily_rate);
        $this->assertEquals(765.00, (float) $d->salary_deduction_amount);
        $this->assertSame(0, LeaveCredit::count());
        $this->assertSame(0, LeaveCreditTransaction::count());
    }

    public function test_ssd_chief_is_charged_to_vl_like_track_a(): void
    {
        $chief = $this->employee('Plantilla Teaching');
        Division::create(['division_name' => 'SSD Division', 'acronym' => 'SSD', 'division_chief_id' => $chief->id, 'status' => 'active']);
        $this->credit($chief, $this->vl, 1);
        $this->lates245($chief);

        $d = $this->service()->prepareFor($chief, 2026, 9);

        $this->assertSame('leave_credit', $d->basis);
        $this->assertEquals(0.510, (float) $d->charged_vl);
        $this->assertEquals(0.0, (float) $d->lwop_days);
    }

    public function test_an_excluded_day_is_not_charged(): void
    {
        $user = $this->employee();
        $this->credit($user, $this->vl, 5);
        $this->lates245($user);
        $d = $this->service()->prepareFor($user, 2026, 9);

        $d->lines()->where('work_date', '2026-09-03')->first()->update(['is_excluded' => true, 'exclusion_reason' => 'OB']);
        $d = $this->service()->recompute($d);

        $this->assertSame(205, (int) $d->chargeable_minutes_vl);
        $this->assertEquals(40.0, (float) $d->excluded_minutes);
        $this->assertEquals(0.427, (float) $d->charged_vl);   // 3 h (.375) + 25 min (.052)
    }

    public function test_lines_charged_to_sl_use_the_sl_bucket(): void
    {
        $user = $this->employee();
        $this->credit($user, $this->vl, 5);
        $this->credit($user, $this->sl, 5);
        $this->lates245($user);
        $d = $this->service()->prepareFor($user, 2026, 9);

        $d->lines()->where('work_date', '2026-09-03')->first()->update(['charge_to' => 'SL']);
        $d = $this->service()->recompute($d);

        $this->assertSame(205, (int) $d->chargeable_minutes_vl);
        $this->assertSame(40, (int) $d->chargeable_minutes_sl);
        $this->assertEquals(0.427, (float) $d->charged_vl);
        $this->assertEquals(0.083, (float) $d->charged_sl);   // 40 min
        $this->assertEquals(0.510, (float) $d->day_equivalent);
    }

    public function test_monthly_total_is_converted_once_not_per_day(): void
    {
        $user = $this->employee();
        $this->credit($user, $this->vl, 5);
        foreach (['2026-09-01', '2026-09-02', '2026-09-03'] as $date) {
            $this->dtr($user, $date, 7);
        }

        $d = $this->service()->prepareFor($user, 2026, 9);

        $this->assertEquals(0.044, (float) $d->day_equivalent);   // 21 min, not 3 x .015
    }

    public function test_daily_rate_and_amount_are_rounded_to_centavos(): void
    {
        $user = $this->employee('Plantilla Teaching');
        $this->payrollItem($user, 2026, 8, 25000);
        $this->dtr($user, '2026-09-01', 0, 240);   // 4 h = .500 day

        $d = $this->service()->prepareFor($user, 2026, 9);

        $this->assertEquals(1136.36, (float) $d->daily_rate);
        $this->assertEquals(568.18, (float) $d->salary_deduction_amount);
    }

    public function test_a_manual_salary_survives_recompute(): void
    {
        $user = $this->employee('Plantilla Teaching');
        $this->payrollItem($user, 2026, 8, 33000);
        $this->lates245($user);
        $d = $this->service()->prepareFor($user, 2026, 9);

        $d->update(['monthly_salary' => 44000, 'salary_source' => 'manual', 'salary_source_ref' => 'HR entry']);
        $d = $this->service()->recompute($d);

        $this->assertSame('manual', $d->salary_source);
        $this->assertEquals(2000.00, (float) $d->daily_rate);
        $this->assertEquals(1020.00, (float) $d->salary_deduction_amount);   // .510 x 2000
    }
}
