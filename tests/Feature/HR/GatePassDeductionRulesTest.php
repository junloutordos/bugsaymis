<?php

namespace Tests\Feature\HR;

use App\Models\GatePass;
use App\Models\HR\DtrRecord;
use App\Models\HR\EmployeeSchedule;
use App\Models\User;
use App\Services\HR\DTRService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use ReflectionMethod;
use Tests\TestCase;

/** How gate passes come off the DTR: official time 07:30–16:30, lunch 12:00–13:00; 2026-11-26 is a Thursday. */
class GatePassDeductionRulesTest extends TestCase
{
    use RefreshDatabase;

    private const NEW_DAY = '2026-11-26';
    private const OLD_DAY = '2026-11-24';

    private function employee(): User
    {
        $user = User::factory()->create([
            'emp_category' => 'Plantilla Non-Teaching', 'status' => 'active', 'badge_id' => (string) random_int(1000, 999999),
        ]);
        $day = ['time_in' => '07:30', 'time_out' => '16:30', 'lunch_start' => '12:00', 'lunch_end' => '13:00'];
        EmployeeSchedule::create([
            'user_id' => $user->id, 'name' => 'Regular', 'work_days' => ['Mon', 'Tue', 'Wed', 'Thu', 'Fri'],
            'daily_schedules' => array_fill_keys(['Mon', 'Tue', 'Wed', 'Thu', 'Fri'], $day),
            'status' => 'approved', 'effective_date' => '2026-01-01',
        ]);

        return $user;
    }

    private function pass(User $user, array $attrs = []): GatePass
    {
        return GatePass::create(array_merge([
            'controlno' => 'GP-'.uniqid(), 'badgeNumber' => (int) $user->badge_id, 'gatepass_type' => 'Personal',
            'gatepass_timeout' => '14:30', 'gatepass_timein' => '16:00', 'gatepass_date' => self::NEW_DAY,
            'destination' => 'Town', 'purpose' => 'Errand', 'date_time_approved' => '',
            'actual_timeout' => '14:30', 'actual_timein' => '16:00', 'time_consumed' => '', 'status' => 'Approved',
        ], $attrs));
    }

    private function day(User $user, array $punches = [], string $date = self::NEW_DAY): DtrRecord
    {
        $record = DtrRecord::create(array_merge([
            'user_id' => $user->id, 'work_date' => $date, 'day_type' => 'regular', 'attendance_status' => 'present',
            'time_in_am' => '07:30:00', 'time_out_pm' => '16:30:00',
        ], $punches));
        app(DTRService::class)->recompute($record);

        return $record->fresh();
    }

    private function assertDay(DtrRecord $r, float $hours, int $undertime, int $deducted): void
    {
        $this->assertEquals($hours, (float) $r->hours_worked, 'hours');
        $this->assertEquals($undertime, (float) $r->undertime_minutes, 'undertime');
        $this->assertEquals($deducted, (float) $r->gatepass_deduction_minutes, 'deducted');
    }

    public function test_an_approved_pass_from_the_cut_over_is_deducted(): void
    {
        $user = $this->employee();
        $this->pass($user);

        $this->assertDay($this->day($user), 6.5, 90, 90);
    }

    public function test_generating_the_dtr_applies_the_same_rules(): void
    {
        $user = $this->employee();
        $this->pass($user, ['actual_timeout' => '09:00', 'actual_timein' => '10:00']);
        foreach (['07:30:00' => 'time_in', '16:30:00' => 'time_out'] as $time => $direction) {
            \App\Models\HR\BiometricLog::create([
                'device_employee_id' => $user->badge_id, 'user_id' => $user->id,
                'log_datetime' => self::NEW_DAY.' '.$time, 'log_type' => $direction, 'source' => 'manual', 'is_resolved' => true, 'is_duplicate' => false,
            ]);
        }

        app(DTRService::class)->generate($user->id, self::NEW_DAY, self::NEW_DAY);

        $this->assertDay(DtrRecord::where('user_id', $user->id)->firstOrFail(), 7.0, 60, 60);
    }

    public function test_an_approved_pass_before_the_cut_over_is_left_alone(): void
    {
        $user = $this->employee();
        $this->pass($user, ['gatepass_date' => self::OLD_DAY]);

        $this->assertDay($this->day($user, [], self::OLD_DAY), 8.0, 0, 0);
    }

    public function test_an_old_ocd_approved_personal_pass_computes_as_before(): void
    {
        $user = $this->employee();
        $this->pass($user, ['gatepass_date' => '2026-07-01', 'status' => 'OCD Approved']);

        $this->assertDay($this->day($user, [], '2026-07-01'), 6.5, 0, 90);
    }

    public function test_a_personal_trip_that_returned_counts_as_undertime(): void
    {
        $user = $this->employee();
        $this->pass($user, ['actual_timeout' => '09:00', 'actual_timein' => '10:00']);

        $this->assertDay($this->day($user), 7.0, 60, 60);
    }

    public function test_leaving_early_without_returning_is_counted_once(): void
    {
        $user = $this->employee();
        $this->pass($user, ['actual_timeout' => '15:00', 'actual_timein' => '', 'gatepass_timein' => '16:30']);

        $record = $this->day($user, ['time_out_pm' => '15:00:00']);

        $this->assertDay($record, 6.5, 90, 0);
        $this->assertSame('', GatePass::first()->actual_timein);
    }

    public function test_the_applied_time_in_stands_in_for_a_blank_actual_time_in(): void
    {
        $user = $this->employee();
        $this->pass($user, ['actual_timein' => '', 'gatepass_timein' => '16:00']);

        $this->assertDay($this->day($user), 6.5, 90, 90);
        $this->assertSame('', GatePass::first()->actual_timein);
    }

    public function test_an_old_pass_with_no_actual_time_in_deducts_nothing(): void
    {
        $user = $this->employee();
        $this->pass($user, ['gatepass_date' => self::OLD_DAY, 'status' => 'OCD Approved', 'actual_timein' => '']);

        $this->assertDay($this->day($user, [], self::OLD_DAY), 8.0, 0, 0);
    }

    public function test_a_blank_or_earlier_applied_time_in_deducts_nothing(): void
    {
        foreach (['', '13:00'] as $applied) {
            $user = $this->employee();
            $this->pass($user, ['actual_timein' => '', 'gatepass_timein' => $applied]);

            $this->assertDay($this->day($user), 8.0, 0, 0);
        }
    }

    public function test_no_departure_punch_still_charges_the_undertime(): void
    {
        $user = $this->employee();
        $this->pass($user, ['actual_timeout' => '15:00', 'actual_timein' => '', 'gatepass_timein' => '16:30']);

        $record = $this->day($user, ['time_out_pm' => null]);

        $this->assertEquals(90, (float) $record->undertime_minutes);
        $this->assertEquals(0, (float) $record->hours_worked);
    }

    public function test_a_late_arrival_already_counted_is_not_added_again_as_undertime(): void
    {
        $user = $this->employee();
        $this->pass($user, ['actual_timeout' => '07:30', 'actual_timein' => '09:00']);

        $record = $this->day($user, ['time_in_am' => '09:00:00']);

        $this->assertEquals(0, (float) $record->undertime_minutes);
        $this->assertEquals(0, (float) $record->gatepass_deduction_minutes);
        $this->assertEquals(6.5, (float) $record->hours_worked);
    }

    public function test_official_business_and_official_time_are_not_deducted_but_still_off_campus(): void
    {
        foreach (['Official Business', 'Official Time'] as $type) {
            $user = $this->employee();
            $this->pass($user, ['gatepass_type' => $type, 'actual_timeout' => '09:00', 'actual_timein' => '10:00']);

            $record = $this->day($user);

            $this->assertDay($record, 8.0, 0, 0);
            $passes = app(DTRService::class)->gatepassPassesForBadges([$user->badge_id], self::NEW_DAY, self::NEW_DAY);
            $breakdown = app(DTRService::class)->inCampusBreakdown($record, $passes[$user->badge_id][self::NEW_DAY]);
            $this->assertSame(420, $breakdown['minutes']);
        }
    }

    public function test_cancelling_an_approved_pass_gives_the_time_back(): void
    {
        $user = $this->employee();
        $pass = $this->pass($user);
        $this->day($user);
        $admin = User::factory()->create();
        $role = \App\Models\Role::firstOrCreate(['name' => 'Administrator']);
        $admin->roles()->attach($role);

        $this->actingAs($admin)->postJson(route('gatepass.cancel.request', $pass->id), ['reason' => 'The trip did not push through']);

        $this->assertSame('Cancelled', $pass->fresh()->status);
        $this->assertEquals(0, (float) DtrRecord::where('user_id', $user->id)->first()->gatepass_deduction_minutes);
    }

    public function test_the_dtr_checklist_shows_the_minutes_up_to_the_applied_time_in(): void
    {
        $user = $this->employee();
        $this->pass($user, ['actual_timein' => '', 'gatepass_timein' => '16:00']);

        $method = new ReflectionMethod(\App\Http\Controllers\HR\DtrRecordController::class, 'loadGatepassByDate');
        $method->setAccessible(true);
        $byDate = $method->invoke(app(\App\Http\Controllers\HR\DtrRecordController::class), $user->badge_id, self::NEW_DAY, self::NEW_DAY);

        $this->assertSame(90, $byDate[self::NEW_DAY]['consumed_minutes']);
        $this->assertNull($byDate[self::NEW_DAY]['actual_timein']);
    }

    public function test_the_recompute_command_is_a_dry_run_until_applied_and_skips_locked_days(): void
    {
        $user = $this->employee();
        $stale = DtrRecord::create([
            'user_id' => $user->id, 'work_date' => self::NEW_DAY, 'day_type' => 'regular', 'attendance_status' => 'present',
            'time_in_am' => '07:30:00', 'time_out_pm' => '16:30:00', 'hours_worked' => 8,
        ]);
        $locked = DtrRecord::create([
            'user_id' => $user->id, 'work_date' => '2026-11-27', 'day_type' => 'regular', 'attendance_status' => 'present',
            'time_in_am' => '07:30:00', 'time_out_pm' => '16:30:00', 'hours_worked' => 8, 'is_locked' => true,
        ]);
        $this->pass($user);
        $this->pass($user, ['gatepass_date' => '2026-11-27']);

        Artisan::call('gatepass:recompute-deductions');
        $this->assertEquals(8.0, (float) $stale->fresh()->hours_worked);
        $this->assertStringContainsString('2026-11-27', Artisan::output());

        Artisan::call('gatepass:recompute-deductions', ['--apply' => true]);
        $this->assertEquals(6.5, (float) $stale->fresh()->hours_worked);
        $this->assertEquals(8.0, (float) $locked->fresh()->hours_worked);
    }
}
