<?php

namespace Tests\Feature\HR;

use App\Models\FacultyLoading\TeacherOfficialTime;
use App\Models\HR\BiometricLog;
use App\Models\HR\EmployeeSchedule;
use App\Models\User;
use App\Services\HR\DTRService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionClass;
use Tests\TestCase;

class DtrLunchFallbackTest extends TestCase
{
    use RefreshDatabase;

    private function lateAndUndertime(EmployeeSchedule $schedule, array $punches): array
    {
        $date = '2026-09-15'; // Tuesday
        $logs = collect(array_map(fn ($p) => new BiometricLog(['log_datetime' => "{$date} {$p}:00"]), $punches));
        $svc = new DTRService();
        $call = function (string $m, ...$a) use ($svc) {
            $x = (new ReflectionClass($svc))->getMethod($m);
            $x->setAccessible(true);

            return $x->invoke($svc, ...$a);
        };
        [$amIn, $amOut, $pmIn, $pmOut] = $call('parsePunches', $logs, $date, $schedule);

        return [
            (float) $call('computeLateMinutes', $amIn, $pmIn, $date, $schedule),
            (float) $call('computeUndertimeMinutes', $amOut, $pmOut, $date, $schedule),
        ];
    }

    private function schedule(User $user, array $day): EmployeeSchedule
    {
        return EmployeeSchedule::create([
            'user_id' => $user->id,
            'name' => 'Faculty',
            'work_days' => ['Tue'],
            'daily_schedules' => ['Tue' => $day],
            'status' => 'approved',
            'effective_date' => '2026-01-01',
        ]);
    }

    public function test_schedule_without_lunch_uses_faculty_official_time_lunch(): void
    {
        $user = User::factory()->create();
        TeacherOfficialTime::create([
            'user_id' => $user->id, 'day_of_week' => 'Tuesday',
            'start_time' => '07:30', 'end_time' => '16:30',
            'lunch_start' => '10:20', 'lunch_end' => '11:20',
        ]);
        $schedule = $this->schedule($user, ['time_in' => '07:30', 'time_out' => '16:30']);

        [$late, $undertime] = $this->lateAndUndertime($schedule, ['07:25', '10:20', '11:20', '16:35']);

        $this->assertSame(0.0, $late);
        $this->assertSame(0.0, $undertime);
    }

    public function test_malformed_schedule_lunch_falls_back_to_official_time_lunch(): void
    {
        $user = User::factory()->create();
        TeacherOfficialTime::create([
            'user_id' => $user->id, 'day_of_week' => 'Tuesday',
            'start_time' => '07:30', 'end_time' => '16:30',
            'lunch_start' => '11:10', 'lunch_end' => '12:10',
        ]);
        $schedule = $this->schedule($user, [
            'time_in' => '07:30', 'time_out' => '16:30', 'lunch_start' => '12:00', 'lunch_end' => '01:46',
        ]);

        [$late, $undertime] = $this->lateAndUndertime($schedule, ['07:25', '11:15', '12:05', '16:35']);

        $this->assertSame(0.0, $late);
        $this->assertSame(0.0, $undertime);
    }
}
