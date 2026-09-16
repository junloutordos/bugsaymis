<?php

namespace Tests\Unit;

use App\Models\HR\BiometricLog;
use App\Models\HR\EmployeeSchedule;
use App\Models\HR\OnlineTimePunch;
use App\Services\HR\DTRService;
use Illuminate\Support\Collection;
use ReflectionClass;
use Tests\TestCase;

class DTRServicePunchParsingTest extends TestCase
{
    public function test_final_lunch_window_punch_is_pm_in_not_pm_out(): void
    {
        $result = $this->parsePunches([
            '2026-06-22 07:53:32',
            '2026-06-22 07:53:34',
            '2026-06-22 12:28:57',
            '2026-06-22 12:28:58',
            '2026-06-22 12:30:07',
        ]);

        $this->assertSame([
            '07:53:32',
            '12:28:57',
            '12:30:07',
            null,
        ], $result);
    }

    public function test_real_afternoon_departure_stays_pm_out(): void
    {
        $result = $this->parsePunches([
            '2026-06-23 07:53:32',
            '2026-06-23 12:28:57',
            '2026-06-23 12:30:07',
            '2026-06-23 17:04:31',
        ]);

        $this->assertSame([
            '07:53:32',
            '12:28:57',
            '12:30:07',
            '17:04:31',
        ], $result);
    }

    public function test_two_punches_seconds_apart_collapse_to_time_in_am_only(): void
    {
        // Real production pattern: a biometric device double-logging one
        // physical scan a few seconds apart. Must not be read as a full day.
        $result = $this->parsePunches([
            '2026-06-23 07:07:19',
            '2026-06-23 07:07:21',
        ]);

        $this->assertSame([
            '07:07:19',
            null,
            null,
            null,
        ], $result);
    }

    public function test_two_punches_under_thirty_minutes_apart_collapse_to_time_in_am_only(): void
    {
        $result = $this->parsePunches([
            '2026-06-23 08:00:00',
            '2026-06-23 08:15:00',
        ]);

        $this->assertSame([
            '08:00:00',
            null,
            null,
            null,
        ], $result);
    }

    public function test_two_punches_half_day_am_departure_sets_time_out_am(): void
    {
        // Genuine half-day-AM session (e.g. approved half-day leave): both
        // punches are before noon and at least 30 minutes apart.
        $result = $this->parsePunches([
            '2026-06-23 08:00:00',
            '2026-06-23 11:00:00',
        ]);

        $this->assertSame([
            '08:00:00',
            '11:00:00',
            null,
            null,
        ], $result);
    }

    public function test_multiple_clustered_morning_punches_with_no_valid_session_stay_time_in_am_only(): void
    {
        // Real production pattern: a bulk .dat import containing two pairs
        // of device double-taps (each pair a few seconds apart), so no gap
        // is ever wide enough to count as a credible AM-out — the last
        // punch must not still default to time_out_pm.
        $result = $this->parsePunches([
            '2026-09-07 07:16:05',
            '2026-09-07 07:16:08',
            '2026-09-07 07:22:06',
            '2026-09-07 07:22:08',
        ]);

        $this->assertSame([
            '07:16:05',
            null,
            null,
            null,
        ], $result);
    }

    public function test_short_lunch_as_last_two_punches_with_no_real_pm_out_splits_am_out_and_pm_in(): void
    {
        // Real production pattern (Alcando, Darrell, 2026-09-16): AM-in
        // logged twice (device duplicate), then a 1-minute lunch pair with
        // no further punch that day (employee never tapped end-of-day).
        // The "only remaining middle punch" heuristic must not swallow the
        // AM-out into PM-in just because array-boundary parity leaves no
        // room for a distinct PM-in index — the true signal is whether the
        // assumed last punch is actually a credible end-of-day departure.
        $result = $this->parsePunches([
            '2026-09-16 08:08:31',
            '2026-09-16 08:08:31',
            '2026-09-16 12:37:21',
            '2026-09-16 12:38:08',
        ]);

        $this->assertSame([
            '08:08:31',
            '12:37:21',
            '12:38:08',
            null,
        ], $result);
    }

    public function test_final_lunch_window_punch_is_pm_in_not_pm_out_with_only_one_middle_candidate(): void
    {
        // Original intent of the "only remaining middle punch" heuristic:
        // a solo lunch-window punch followed by a genuinely later, credible
        // end-of-day departure must still become PM-in, not AM-out.
        $result = $this->parsePunches([
            '2026-06-23 08:00:00',
            '2026-06-23 13:00:00',
            '2026-06-23 17:00:00',
        ]);

        $this->assertSame([
            '08:00:00',
            null,
            '13:00:00',
            '17:00:00',
        ], $result);
    }

    public function test_two_punches_full_day_stays_time_out_pm(): void
    {
        // Regression guard: a normal two-punch full day (AM-in, PM-out with
        // no lunch tap) must keep landing in time_out_pm, unchanged.
        $result = $this->parsePunches([
            '2026-06-23 08:00:00',
            '2026-06-23 17:00:00',
        ]);

        $this->assertSame([
            '08:00:00',
            null,
            null,
            '17:00:00',
        ], $result);
    }

    public function test_online_pm_out_merges_with_earlier_physical_punches(): void
    {
        $result = $this->mergePunches(
            ['2026-06-23 07:53:32', '2026-06-23 12:05:00'],
            ['time_out_pm' => '2026-06-23 17:04:31']
        );

        $this->assertSame([
            '07:53:32',
            '12:05:00',
            null,
            '17:04:31',
        ], $result);
    }

    public function test_online_slot_does_not_populate_an_unselected_slot(): void
    {
        $result = $this->mergePunches(
            ['2026-06-23 07:53:32'],
            ['time_out_am' => '2026-06-23 12:05:00']
        );

        $this->assertSame([
            '07:53:32',
            '12:05:00',
            null,
            null,
        ], $result);
    }

    public function test_online_only_punches_keep_their_selected_slots(): void
    {
        $result = $this->mergePunches(
            [],
            [
                'time_in_pm'  => '2026-06-23 13:02:00',
                'time_out_pm' => '2026-06-23 17:04:31',
            ]
        );

        $this->assertSame([
            null,
            null,
            '13:02:00',
            '17:04:31',
        ], $result);
    }

    private function parsePunches(array $datetimes): array
    {
        $logs = new Collection(array_map(function (string $datetime) {
            return new BiometricLog([
                'log_datetime' => $datetime,
            ]);
        }, $datetimes));

        $schedule = new EmployeeSchedule([
            'daily_schedules' => [
                'Mon' => ['time_in' => '08:00', 'time_out' => '17:00'],
                'Tue' => ['time_in' => '08:00', 'time_out' => '17:00'],
                'Wed' => ['time_in' => '08:00', 'time_out' => '17:00'],
                'Thu' => ['time_in' => '08:00', 'time_out' => '17:00'],
                'Fri' => ['time_in' => '08:00', 'time_out' => '17:00'],
            ],
        ]);

        $method = (new ReflectionClass(DTRService::class))->getMethod('parsePunches');
        $method->setAccessible(true);

        return $method->invoke(new DTRService(), $logs, substr($datetimes[0], 0, 10), $schedule);
    }

    private function mergePunches(array $biometricDatetimes, array $onlineByType): array
    {
        $biometricLogs = new Collection(array_map(function (string $datetime) {
            return new BiometricLog(['log_datetime' => $datetime]);
        }, $biometricDatetimes));

        $onlinePunches = new Collection();
        foreach ($onlineByType as $type => $datetime) {
            $onlinePunches->push(new OnlineTimePunch([
                'punch_type' => $type,
                'punched_at' => $datetime,
            ]));
        }

        $schedule = new EmployeeSchedule([
            'daily_schedules' => [
                'Mon' => ['time_in' => '08:00', 'time_out' => '17:00'],
                'Tue' => ['time_in' => '08:00', 'time_out' => '17:00'],
                'Wed' => ['time_in' => '08:00', 'time_out' => '17:00'],
                'Thu' => ['time_in' => '08:00', 'time_out' => '17:00'],
                'Fri' => ['time_in' => '08:00', 'time_out' => '17:00'],
            ],
        ]);

        $method = (new ReflectionClass(DTRService::class))->getMethod('mergePunches');
        $method->setAccessible(true);

        return $method->invoke(
            new DTRService(),
            $biometricLogs,
            $onlinePunches,
            '2026-06-23',
            $schedule
        );
    }
}
