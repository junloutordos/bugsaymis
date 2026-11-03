<?php

namespace Tests\Unit;

use App\Models\HR\Holiday;
use App\Services\HR\HolidayCalendar;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * HolidayCalendar::fit() — fitting a no-work window onto an 08:00-17:00 day with lunch 12:00-13:00.
 */
class HolidayCalendarFitTest extends TestCase
{
    private const IN = 480, OUT = 1020, LS = 720, LE = 780;

    private function fit(array $window): ?array
    {
        return HolidayCalendar::fit($window, self::IN, self::OUT, self::LS, self::LE);
    }

    public function test_morning_holiday_moves_expected_arrival_to_the_end_of_lunch(): void
    {
        $fit = $this->fit([0, 720]);

        $this->assertFalse($fit['fully']);
        $this->assertSame(780, $fit['in']);          // 13:00
        $this->assertNull($fit['out']);
        $this->assertSame(240, $fit['excused']);
        $this->assertSame(240, $fit['required']);
        $this->assertSame(480, $fit['full_required']);
    }

    public function test_afternoon_holiday_moves_expected_departure_to_the_start_of_lunch(): void
    {
        $fit = $this->fit([720, 1440]);

        $this->assertFalse($fit['fully']);
        $this->assertNull($fit['in']);
        $this->assertSame(720, $fit['out']);         // 12:00
        $this->assertSame(240, $fit['excused']);
        $this->assertSame(240, $fit['required']);
    }

    public function test_custom_range_at_the_end_of_the_day_sets_the_new_departure(): void
    {
        $fit = $this->fit([840, 1020]);              // 14:00-17:00

        $this->assertSame(840, $fit['out']);
        $this->assertSame(180, $fit['excused']);
        $this->assertSame(300, $fit['required']);
    }

    public function test_range_starting_inside_lunch_snaps_the_departure_to_lunch_start(): void
    {
        $this->assertSame(720, $this->fit([750, 1020])['out']);   // 12:30-17:00
    }

    public function test_custom_range_at_the_start_of_the_day_sets_the_new_arrival(): void
    {
        $fit = $this->fit([0, 600]);                 // until 10:00

        $this->assertSame(600, $fit['in']);
        $this->assertSame(120, $fit['excused']);
    }

    public function test_range_ending_inside_lunch_snaps_the_arrival_to_lunch_end(): void
    {
        $this->assertSame(780, $this->fit([0, 750])['in']);       // until 12:30
    }

    public function test_range_inside_the_day_only_shrinks_the_required_minutes(): void
    {
        $fit = $this->fit([600, 660]);               // 10:00-11:00

        $this->assertNull($fit['in']);
        $this->assertNull($fit['out']);
        $this->assertSame(60, $fit['excused']);
        $this->assertSame(420, $fit['required']);
    }

    public function test_window_covering_the_whole_working_day_is_fully_excused(): void
    {
        $this->assertTrue($this->fit([0, 1440])['fully']);
        $this->assertTrue($this->fit([480, 1020])['fully']);
    }

    #[DataProvider('untouchedWindows')]
    public function test_window_that_leaves_the_working_day_alone_returns_null(array $window): void
    {
        $this->assertNull($this->fit($window));
    }

    public static function untouchedWindows(): array
    {
        return [
            'after the shift'      => [[1020, 1200]],
            'before the shift'     => [[0, 480]],
            'inside the lunch'     => [[730, 770]],
            'exactly the lunch'    => [[720, 780]],
        ];
    }

    public function test_worked_fraction_for_half_days_is_exactly_one_half(): void
    {
        $this->assertSame(0.5, (new Holiday(['coverage' => 'am']))->workedFraction());
        $this->assertSame(0.5, (new Holiday(['coverage' => 'pm']))->workedFraction());
        $this->assertSame(1.0, (new Holiday(['coverage' => 'full']))->workedFraction());
    }

    public function test_worked_fraction_for_a_range_is_proportional_to_a_standard_day(): void
    {
        $oneHour = new Holiday(['coverage' => 'range', 'start_time' => '16:00', 'end_time' => '17:00']);
        $this->assertSame(0.875, $oneHour->workedFraction());

        $acrossLunch = new Holiday(['coverage' => 'range', 'start_time' => '11:00', 'end_time' => '14:00']);
        $this->assertSame(0.75, $acrossLunch->workedFraction());   // 11-12 and 13-14 excused
    }

    public function test_coverage_labels(): void
    {
        $this->assertSame('Whole day', (new Holiday(['coverage' => 'full']))->coverageLabel());
        $this->assertSame('Morning only', (new Holiday(['coverage' => 'am']))->coverageLabel());
        $this->assertSame('Afternoon only', (new Holiday(['coverage' => 'pm']))->coverageLabel());
        $this->assertSame(
            '1:00 PM - 5:00 PM',
            (new Holiday(['coverage' => 'range', 'start_time' => '13:00:00', 'end_time' => '17:00:00']))->coverageLabel()
        );
    }
}
