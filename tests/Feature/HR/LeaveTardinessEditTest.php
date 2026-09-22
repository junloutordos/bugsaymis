<?php

namespace Tests\Feature\HR;

use App\Models\HR\DtrRecord;
use App\Models\HR\LeaveApplication;
use App\Models\HR\LeaveCredit;
use App\Models\HR\LeaveType;
use App\Models\User;
use App\Services\HR\LeaveTardinessService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

class LeaveTardinessEditTest extends TestCase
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

    private function draftFor(string $category = 'Plantilla Non-Teaching'): array
    {
        $user = User::factory()->create(['emp_category' => $category, 'account_type' => 'employee', 'status' => 'active']);
        LeaveCredit::create(['user_id' => $user->id, 'leave_type_id' => $this->vl->id, 'year' => 2026, 'earned' => 5]);
        LeaveCredit::create(['user_id' => $user->id, 'leave_type_id' => $this->sl->id, 'year' => 2026, 'earned' => 5]);
        DtrRecord::create(['user_id' => $user->id, 'work_date' => '2026-09-03', 'late_minutes' => 0, 'undertime_minutes' => 40, 'is_locked' => true]);
        DtrRecord::create(['user_id' => $user->id, 'work_date' => '2026-09-05', 'late_minutes' => 20, 'undertime_minutes' => 0, 'is_locked' => true]);

        $draft = $this->service()->prepareFor($user, 2026, 9);

        return [$user, $draft, $draft->lines()->where('work_date', '2026-09-03')->first()];
    }

    private function slApplication(User $user, string $date, string $status = 'approved'): LeaveApplication
    {
        return LeaveApplication::create([
            'user_id' => $user->id, 'leave_type_id' => $this->sl->id,
            'date_from' => $date, 'date_to' => $date, 'dates' => [$date],
            'days_applied' => 0.5, 'status' => $status,
        ]);
    }

    public function test_excluding_a_day_needs_a_reason_and_can_be_undone(): void
    {
        [, $draft, $line] = $this->draftFor();

        try {
            $this->service()->excludeLine($line, true, '   ');
            $this->fail('A blank reason must be rejected.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('reason', $e->getMessage());
        }

        $excluded = $this->service()->excludeLine($line, true, 'Work suspension');
        $this->assertSame(20, (int) $excluded->chargeable_minutes_vl);
        $this->assertSame('Work suspension', $line->fresh()->exclusion_reason);

        $restored = $this->service()->excludeLine($line->fresh(), false);
        $this->assertSame(60, (int) $restored->chargeable_minutes_vl);
        $this->assertNull($line->fresh()->exclusion_reason);
    }

    public function test_charging_to_sl_needs_an_approved_sl_application_that_covers_the_day(): void
    {
        [$user, , $line] = $this->draftFor();
        $this->slApplication($user, '2026-09-05');                       // covers a different day
        $this->slApplication($user, '2026-09-03', 'pending');            // not approved

        try {
            $this->service()->chargeLineTo($line, 'SL');
            $this->fail('No approved SL application covers 2026-09-03.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('No approved Sick Leave application covers 2026-09-03', $e->getMessage());
        }

        $app = $this->slApplication($user, '2026-09-03');
        $draft = $this->service()->chargeLineTo($line, 'SL');

        $this->assertSame($app->id, $line->fresh()->sl_application_id);
        $this->assertSame(40, (int) $draft->chargeable_minutes_sl);
        $this->assertSame(20, (int) $draft->chargeable_minutes_vl);
    }

    public function test_switching_back_to_vl_clears_the_sl_link(): void
    {
        [$user, , $line] = $this->draftFor();
        $this->slApplication($user, '2026-09-03');
        $this->service()->chargeLineTo($line, 'SL');

        $draft = $this->service()->chargeLineTo($line->fresh(), 'VL');

        $this->assertNull($line->fresh()->sl_application_id);
        $this->assertSame(0, (int) $draft->chargeable_minutes_sl);
    }

    public function test_salary_track_employees_cannot_charge_sl(): void
    {
        [$teacher, , $line] = $this->draftFor('Plantilla Teaching');
        $this->slApplication($teacher, '2026-09-03');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('no leave credits');
        $this->service()->chargeLineTo($line, 'SL');
    }

    public function test_only_vl_and_sl_are_valid_charge_targets(): void
    {
        [, , $line] = $this->draftFor();

        $this->expectException(RuntimeException::class);
        $this->service()->chargeLineTo($line, 'CTO');
    }

    public function test_manual_salary_is_recorded_and_used(): void
    {
        [, $draft] = $this->draftFor('Plantilla Teaching');

        $updated = $this->service()->setManualSalary($draft, 44000);

        $this->assertSame('manual', $updated->salary_source);
        $this->assertEquals(44000.00, (float) $updated->monthly_salary);
        $this->assertEquals(2000.00, (float) $updated->daily_rate);
        $this->assertGreaterThan(0, (float) $updated->salary_deduction_amount);

        $this->expectException(RuntimeException::class);
        $this->service()->setManualSalary($draft, 0);
    }
}
