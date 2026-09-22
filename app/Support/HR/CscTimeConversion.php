<?php

namespace App\Support\HR;

/**
 * CSC Table IV — Conversion of Working Hours/Minutes into Fractions of a Day
 * (CSC Memorandum Circular No. 14 s.1999, amending MC No. 41 s.1998; 8-hour day).
 *
 * A literal lookup, NOT a formula: the table is minutes/480 rounded to 3 decimals,
 * except that CSC rounds the exact halves DOWN (6, 18, 30, 42 and 54 minutes), so
 * round(minutes / 480, 3) would be off by .001 there.
 */
final class CscTimeConversion
{
    public const MINUTES_PER_DAY = 480;

    /** Hours (1–8) => equivalent day. */
    private const HOURS = [
        1 => 0.125, 2 => 0.250, 3 => 0.375, 4 => 0.500,
        5 => 0.625, 6 => 0.750, 7 => 0.875, 8 => 1.000,
    ];

    /** Minutes (1–60) => equivalent day. */
    private const MINUTES = [
        1 => 0.002,
        2 => 0.004,
        3 => 0.006,
        4 => 0.008,
        5 => 0.010,
        6 => 0.012,
        7 => 0.015,
        8 => 0.017,
        9 => 0.019,
        10 => 0.021,
        11 => 0.023,
        12 => 0.025,
        13 => 0.027,
        14 => 0.029,
        15 => 0.031,
        16 => 0.033,
        17 => 0.035,
        18 => 0.037,
        19 => 0.040,
        20 => 0.042,
        21 => 0.044,
        22 => 0.046,
        23 => 0.048,
        24 => 0.050,
        25 => 0.052,
        26 => 0.054,
        27 => 0.056,
        28 => 0.058,
        29 => 0.060,
        30 => 0.062,
        31 => 0.065,
        32 => 0.067,
        33 => 0.069,
        34 => 0.071,
        35 => 0.073,
        36 => 0.075,
        37 => 0.077,
        38 => 0.079,
        39 => 0.081,
        40 => 0.083,
        41 => 0.085,
        42 => 0.087,
        43 => 0.090,
        44 => 0.092,
        45 => 0.094,
        46 => 0.096,
        47 => 0.098,
        48 => 0.100,
        49 => 0.102,
        50 => 0.104,
        51 => 0.106,
        52 => 0.108,
        53 => 0.110,
        54 => 0.112,
        55 => 0.115,
        56 => 0.117,
        57 => 0.119,
        58 => 0.121,
        59 => 0.123,
        60 => 0.125,
    ];

    /**
     * Fraction of a day for a TOTAL number of minutes (e.g. the whole month's lates):
     * whole 480-minute days, then the hours row, then the minutes row.
     */
    public static function fractionOfDay(int|float $totalMinutes): float
    {
        $total = (int) round($totalMinutes);
        if ($total <= 0) {
            return 0.0;
        }

        $days      = intdiv($total, self::MINUTES_PER_DAY);
        $remainder = $total % self::MINUTES_PER_DAY;
        $hours     = intdiv($remainder, 60);
        $minutes   = $remainder % 60;

        return round(
            $days + (self::HOURS[$hours] ?? 0.0) + (self::MINUTES[$minutes] ?? 0.0),
            3
        );
    }
}
