<?php

namespace Tests\Unit;

use App\Models\HR\EmployeeSchedule;
use App\Services\HR\DTRService;
use ReflectionClass;
use Tests\TestCase;

class DTRServiceLunchWindowTest extends TestCase
{
    private const DATE = '2026-09-15'; // Tuesday

    /** @return array{late: float, undertime: float, parsed: array} */
    private function compute(string $in, string $out, ?string $lunchStart, ?string $lunchEnd, array $punches): array
    {
        $day = ['time_in' => $in, 'time_out' => $out];
        if ($lunchStart !== null) {
            $day['lunch_start'] = $lunchStart;
            $day['lunch_end'] = $lunchEnd;
        }
        $schedule = new EmployeeSchedule(['daily_schedules' => ['Tue' => $day]]);
        $logs = collect(array_map(
            fn ($p) => new \App\Models\HR\BiometricLog(['log_datetime' => self::DATE . " {$p}:00"]),
            $punches
        ));

        $svc = new DTRService();
        $call = function (string $m, ...$a) use ($svc) {
            $x = (new ReflectionClass($svc))->getMethod($m);
            $x->setAccessible(true);

            return $x->invoke($svc, ...$a);
        };

        [$amIn, $amOut, $pmIn, $pmOut] = $call('parsePunches', $logs, self::DATE, $schedule);

        return [
            'late' => $call('computeLateMinutes', $amIn, $pmIn, self::DATE, $schedule),
            'undertime' => $call('computeUndertimeMinutes', $amOut, $pmOut, self::DATE, $schedule),
            'parsed' => [$amIn, $amOut, $pmIn, $pmOut],
        ];
    }

    /** @dataProvider officialLunches */
    public function test_punches_inside_the_approved_lunch_window_are_never_charged(string $ls, string $le, array $punches): void
    {
        $r = $this->compute('07:30', '16:30', $ls, $le, $punches);

        $this->assertSame(0.0, (float) $r['late']);
        $this->assertSame(0.0, (float) $r['undertime']);
        $this->assertNotNull($r['parsed'][1]);
        $this->assertNotNull($r['parsed'][2]);
    }

    public static function officialLunches(): array
    {
        return [
            'early 10:20-11:20' => ['10:20', '11:20', ['07:25', '10:20', '11:20', '16:35']],
            'mid 11:10-12:10' => ['11:10', '12:10', ['07:25', '11:15', '12:05', '16:35']],
            'standard 12-1 exact' => ['12:00', '13:00', ['07:25', '12:00', '13:00', '16:35']],
            'late 12:30-13:30' => ['12:30', '13:30', ['07:25', '12:35', '13:25', '16:35']],
        ];
    }

    public function test_malformed_lunch_window_does_not_charge_hundreds_of_minutes(): void
    {
        // 12:00 -> 01:46 is an AM/PM typo already stored on approved schedules.
        $r = $this->compute('07:30', '16:30', '12:00', '01:46', ['07:25', '12:05', '12:55', '16:35']);

        $this->assertSame(0.0, (float) $r['late']);
        $this->assertSame(0.0, (float) $r['undertime']);
    }

    public function test_returning_after_lunch_end_is_still_late(): void
    {
        $r = $this->compute('07:30', '16:30', '12:00', '13:00', ['07:25', '12:05', '13:10', '16:35']);

        $this->assertSame(10.0, (float) $r['late']);
    }

    public function test_pm_typo_lunch_with_no_valid_replacement_is_not_charged_against_a_guessed_window(): void
    {
        // 22:50-23:50 is really a 10:50-11:50 lunch typed on the wrong AM/PM half.
        $r = $this->compute('07:30', '16:30', '22:50', '23:50', ['07:25', '10:55', '11:50', '16:35']);

        $this->assertSame(0.0, (float) $r['late']);
        $this->assertSame(0.0, (float) $r['undertime']);
    }

    public function test_afternoon_only_shift_is_late_against_its_scheduled_time_in(): void
    {
        $r = $this->compute('13:00', '16:00', null, null, ['13:06', '16:02']);

        $this->assertSame(6.0, (float) $r['late']);
    }

    public function test_afternoon_only_shift_with_a_stray_lunch_entry_is_late_against_time_in(): void
    {
        $r = $this->compute('13:00', '16:00', '12:00', '13:00', ['13:14', '16:02']);

        $this->assertSame(14.0, (float) $r['late']);
    }
}
