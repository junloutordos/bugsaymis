<?php

namespace Tests\Unit;

use App\Support\HR\CscTimeConversion;
use PHPUnit\Framework\TestCase;

class CscTimeConversionTest extends TestCase
{
    public function test_zero_and_negative_minutes_convert_to_zero(): void
    {
        $this->assertSame(0.0, CscTimeConversion::fractionOfDay(0));
        $this->assertSame(0.0, CscTimeConversion::fractionOfDay(-5));
    }

    public function test_official_anchor_values(): void
    {
        $this->assertSame(0.002, CscTimeConversion::fractionOfDay(1));
        $this->assertSame(0.031, CscTimeConversion::fractionOfDay(15));
        $this->assertSame(0.062, CscTimeConversion::fractionOfDay(30));
        $this->assertSame(0.094, CscTimeConversion::fractionOfDay(45));
        $this->assertSame(0.125, CscTimeConversion::fractionOfDay(60));
    }

    public function test_exact_half_points_round_down_like_csc_not_up(): void
    {
        $this->assertSame(0.012, CscTimeConversion::fractionOfDay(6));
        $this->assertSame(0.037, CscTimeConversion::fractionOfDay(18));
        $this->assertSame(0.062, CscTimeConversion::fractionOfDay(30));
        $this->assertSame(0.087, CscTimeConversion::fractionOfDay(42));
        $this->assertSame(0.112, CscTimeConversion::fractionOfDay(54));
    }

    public function test_hours_and_minutes_combine(): void
    {
        $this->assertSame(0.127, CscTimeConversion::fractionOfDay(61));   // 1 h + 1 min
        $this->assertSame(0.510, CscTimeConversion::fractionOfDay(245));  // 4 h + 5 min
        $this->assertSame(0.875, CscTimeConversion::fractionOfDay(420));  // 7 h
    }

    public function test_full_days_and_remainders(): void
    {
        $this->assertSame(1.0, CscTimeConversion::fractionOfDay(480));
        $this->assertSame(1.002, CscTimeConversion::fractionOfDay(481));
        $this->assertSame(2.0, CscTimeConversion::fractionOfDay(960));
        $this->assertSame(2.083, CscTimeConversion::fractionOfDay(1000)); // 2 days + 40 min
    }

    public function test_fractional_input_is_rounded_to_whole_minutes(): void
    {
        $this->assertSame(0.031, CscTimeConversion::fractionOfDay(14.6));
    }

    public function test_monthly_total_is_not_the_sum_of_per_day_conversions(): void
    {
        // 3 days x 7 min: converting the 21-minute total (.044) differs from 3 x .015 (.045).
        $this->assertSame(0.044, CscTimeConversion::fractionOfDay(21));
        $this->assertNotSame(round(3 * CscTimeConversion::fractionOfDay(7), 3), CscTimeConversion::fractionOfDay(21));
    }

    public function test_every_minute_row_is_within_rounding_of_minutes_over_480(): void
    {
        $previous = 0.0;
        foreach (range(1, 60) as $minutes) {
            $value = CscTimeConversion::fractionOfDay($minutes);
            $this->assertEqualsWithDelta($minutes / 480, $value, 0.00051, "row {$minutes}");
            $this->assertGreaterThanOrEqual($previous, $value, "row {$minutes} must not decrease");
            $previous = $value;
        }
    }
}
