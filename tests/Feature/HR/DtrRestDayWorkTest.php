<?php

namespace Tests\Feature\HR;

use App\Models\HR\BiometricLog;
use App\Models\HR\DtrRecord;
use App\Models\HR\EmployeeSchedule;
use App\Models\HR\Holiday;
use App\Models\HR\OnlineTimePunch;
use App\Models\User;
use App\Services\HR\DTRService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Rest-day (weekend) and whole-day-holiday work: punches always reach the DTR, the row is
 * flagged is_rest_day_work, COS hours are overtime, Plantilla hours are not.
 * 2026-07-25 is a Saturday, 2026-07-27 a Monday.
 */
class DtrRestDayWorkTest extends TestCase
{
    use RefreshDatabase;

    private const SAT = '2026-07-25';

    private function employee(string $category): User
    {
        $user = User::factory()->create(['emp_category' => $category]);

        EmployeeSchedule::create([
            'user_id'        => $user->id,
            'name'           => 'Default Mon-Fri',
            'work_days'      => ['Mon', 'Tue', 'Wed', 'Thu', 'Fri'],
            'time_in'        => '08:00:00',
            'time_out'       => '17:00:00',
            'lunch_start'    => '12:00:00',
            'lunch_end'      => '13:00:00',
            'is_default'     => true,
            'effective_date' => '2026-01-01',
        ]);

        return $user;
    }

    private function biometric(User $user, string $date, array $times): void
    {
        foreach ($times as $time) {
            BiometricLog::create([
                'device_employee_id' => (string) $user->id,
                'user_id'      => $user->id,
                'log_datetime' => "$date $time",
                'log_type'     => 'auto',
                'source'       => 'biometric',
                'is_resolved'  => true,
                'is_duplicate' => false,
            ]);
        }
    }

    private function online(User $user, string $date, string $type, string $time): void
    {
        OnlineTimePunch::create([
            'user_id'      => $user->id,
            'work_date'    => $date,
            'punch_type'   => $type,
            'punched_at'   => "$date $time",
            'match_status' => 'verified',
        ]);
    }

    private function row(User $user, string $date): ?DtrRecord
    {
        return DtrRecord::where('user_id', $user->id)->where('work_date', $date)->first();
    }

    public function test_weekend_online_only_punches_create_a_dtr_row(): void
    {
        $user = $this->employee('Plantilla Teaching');
        $this->online($user, self::SAT, 'time_in_am', '08:10:00');
        $this->online($user, self::SAT, 'time_out_pm', '16:40:00');

        app(DTRService::class)->generate($user->id, self::SAT, self::SAT);

        $r = $this->row($user, self::SAT);
        $this->assertNotNull($r, 'A weekend online punch must create a DTR row.');
        $this->assertSame('regular', $r->day_type);
        $this->assertSame('online_punch', $r->source);
        $this->assertSame('present', $r->attendance_status);
        $this->assertSame('08:10:00', $r->time_in_am);
        $this->assertSame('16:40:00', $r->time_out_pm);
        $this->assertTrue((bool) $r->is_rest_day_work);
        $this->assertGreaterThan(0, (float) $r->hours_worked);
    }

    public function test_weekend_with_no_punches_still_creates_no_row(): void
    {
        $user = $this->employee('COS Non Teaching');

        app(DTRService::class)->generate($user->id, self::SAT, self::SAT);

        $this->assertNull($this->row($user, self::SAT));
    }

    public function test_cos_weekend_hours_are_all_overtime(): void
    {
        $user = $this->employee('COS Non Teaching');
        $this->biometric($user, self::SAT, ['08:00:00', '12:00:00', '13:00:00', '17:00:00']);

        app(DTRService::class)->generate($user->id, self::SAT, self::SAT);

        $r = $this->row($user, self::SAT);
        $this->assertTrue((bool) $r->is_rest_day_work);
        $this->assertEquals(0, (float) $r->late_minutes);
        $this->assertEquals(0, (float) $r->undertime_minutes);
        $this->assertGreaterThan(0, (float) $r->hours_worked);
        $this->assertEquals(round((float) $r->hours_worked * 60, 2), (float) $r->overtime_minutes);
    }

    public function test_cos_teaching_online_weekend_hours_are_overtime_too(): void
    {
        $user = $this->employee('COS Teaching');
        $this->online($user, self::SAT, 'time_in_am', '09:00:00');
        $this->online($user, self::SAT, 'time_out_pm', '15:00:00');

        app(DTRService::class)->generate($user->id, self::SAT, self::SAT);

        $r = $this->row($user, self::SAT);
        $this->assertGreaterThan(0, (float) $r->overtime_minutes);
    }

    public function test_plantilla_weekend_hours_are_not_overtime(): void
    {
        foreach (['Plantilla Teaching', 'Plantilla Non-Teaching'] as $category) {
            $user = $this->employee($category);
            $this->biometric($user, self::SAT, ['08:00:00', '12:00:00', '13:00:00', '17:00:00']);

            app(DTRService::class)->generate($user->id, self::SAT, self::SAT);

            $r = $this->row($user, self::SAT);
            $this->assertTrue((bool) $r->is_rest_day_work, $category);
            $this->assertGreaterThan(0, (float) $r->hours_worked, $category);
            $this->assertEquals(0, (float) $r->overtime_minutes, $category);
        }
    }

    public function test_ordinary_weekday_is_not_flagged_and_keeps_overtime_rule(): void
    {
        $user = $this->employee('COS Non Teaching');
        $this->biometric($user, '2026-07-27', ['08:00:00', '12:00:00', '13:00:00', '18:00:00']);

        app(DTRService::class)->generate($user->id, '2026-07-27', '2026-07-27');

        $r = $this->row($user, '2026-07-27');
        $this->assertFalse((bool) $r->is_rest_day_work);
        $this->assertEquals(60, (float) $r->overtime_minutes, 'Only time past 17:00 counts on a normal weekday.');
    }

    public function test_holiday_worked_cos_hours_are_overtime_and_plantilla_are_not(): void
    {
        Holiday::create([
            'name' => 'Test Holiday', 'holiday_date' => '2026-07-27', 'type' => 'special_non_working',
            'coverage' => 'full', 'is_recurring' => false, 'is_active' => true,
        ]);

        $cos = $this->employee('COS Non Teaching');
        $pla = $this->employee('Plantilla Teaching');
        foreach ([$cos, $pla] as $u) {
            $this->biometric($u, '2026-07-27', ['08:00:00', '12:00:00', '13:00:00', '18:00:00']);
            app(DTRService::class)->generate($u->id, '2026-07-27', '2026-07-27');
        }

        $c = $this->row($cos, '2026-07-27');
        $p = $this->row($pla, '2026-07-27');
        $this->assertSame('holiday_special', $c->day_type);
        $this->assertTrue((bool) $c->is_rest_day_work);
        $this->assertEquals(round((float) $c->hours_worked * 60, 2), (float) $c->overtime_minutes);
        $this->assertTrue((bool) $p->is_rest_day_work);
        $this->assertEquals(0, (float) $p->overtime_minutes);
    }

    public function test_holiday_without_punches_is_not_rest_day_work(): void
    {
        Holiday::create([
            'name' => 'Test Holiday', 'holiday_date' => '2026-07-27', 'type' => 'special_non_working',
            'coverage' => 'full', 'is_recurring' => false, 'is_active' => true,
        ]);
        $user = $this->employee('COS Non Teaching');

        app(DTRService::class)->generate($user->id, '2026-07-27', '2026-07-27');

        $r = $this->row($user, '2026-07-27');
        $this->assertSame('holiday', $r->attendance_status);
        $this->assertFalse((bool) $r->is_rest_day_work);
        $this->assertEquals(0, (float) $r->overtime_minutes);
    }

    public function test_recompute_keeps_cos_weekend_overtime_and_status(): void
    {
        $user = $this->employee('COS Non Teaching');
        $this->biometric($user, self::SAT, ['08:00:00', '12:00:00', '13:00:00', '17:00:00']);
        $svc = app(DTRService::class);
        $svc->generate($user->id, self::SAT, self::SAT);

        $svc->recompute($this->row($user, self::SAT));

        $r = $this->row($user, self::SAT)->fresh();
        $this->assertSame('present', $r->attendance_status);
        $this->assertTrue((bool) $r->is_rest_day_work);
        $this->assertEquals(round((float) $r->hours_worked * 60, 2), (float) $r->overtime_minutes);
        $this->assertEquals(0, (float) $r->late_minutes);
    }
}
