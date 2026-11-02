<?php

namespace App\Services\Payroll\Workbench;

use Carbon\Carbon;

/**
 * Pure payroll rule math for the Plantilla workbench (no DB). Amounts are
 * computed in exact integer arithmetic (centavos / micro-rates) so centavo
 * boundaries never depend on float error (bcmath is not installed).
 */
class PayrollRules
{
    public static function gsisRlip(float $basic): float
    {
        return self::centsToPesos(self::mulDivRound(self::cents($basic), self::micro(config('payroll.gsis_rate')), 1_000_000));
    }

    /** 2.5% of basic clamped to the PHIC income floor/ceiling; half-down matches the accountant's sheet. */
    public static function phicEmployee(float $basic): float
    {
        $base = max((float) config('payroll.phic_floor'), min((float) config('payroll.phic_ceiling'), $basic));

        return self::centsToPesos(self::mulDivRound(self::cents($base), self::micro(config('payroll.phic_rate')), 1_000_000, true));
    }

    /** PERA reduction for leave-without-pay: lwop_days × PERA ÷ 22. */
    public static function peraCut(float $lwopDays): float
    {
        $milli = (int) round($lwopDays * 1000);
        $den   = (int) config('payroll.divisor') * 1000;

        return self::centsToPesos(self::mulDivRound(self::cents((float) config('payroll.pera')), $milli, $den));
    }

    public static function prorate(float $monthly, int $daysEmployed, int $daysInMonth): float
    {
        if ($daysInMonth <= 0) {
            return 0.0;
        }

        return self::centsToPesos(self::mulDivRound(self::cents($monthly), $daysEmployed, $daysInMonth));
    }

    /** @return array{first: float, second: float} */
    public static function halves(float $net): array
    {
        $cents = self::cents($net);
        $first = self::mulDivRound($cents, 1, 2);

        return ['first' => self::centsToPesos($first), 'second' => self::centsToPesos($cents - $first)];
    }

    /** Monday–Friday days from $from to $to inclusive. */
    public static function workingDays(Carbon $from, Carbon $to): int
    {
        $n = 0;
        for ($d = $from->copy()->startOfDay(); $d->lte($to); $d->addDay()) {
            if ($d->isWeekday()) {
                $n++;
            }
        }

        return $n;
    }

    /** Suggested monthly BIR withholding (TRAIN table) — a hint only; the accountant's figure wins. */
    public static function birHint(float $gross, float $tardiness, float $gsis, float $phic, float $pagibig): float
    {
        $taxable = max(0, $gross - $tardiness - $gsis - $phic - $pagibig);

        return self::trainMonthlyTax($taxable);
    }

    /** BIR TRAIN monthly withholding table (RA 10963, 2023 onwards) on taxable compensation. */
    private static function trainMonthlyTax(float $t): float
    {
        $tax = match (true) {
            $t <= 20_833   => 0,
            $t <= 33_332   => ($t - 20_833) * 0.20,
            $t <= 66_666   => 2_500 + ($t - 33_332) * 0.25,
            $t <= 166_666  => 10_833 + ($t - 66_666) * 0.30,
            $t <= 666_666  => 40_833.33 + ($t - 166_666) * 0.32,
            default        => 200_833.33 + ($t - 666_666) * 0.35,
        };

        return round($tax, 2);
    }

    private static function cents(float|int $pesos): int
    {
        return (int) round($pesos * 100);
    }

    private static function micro(float|int $rate): int
    {
        return (int) round($rate * 1_000_000);
    }

    private static function centsToPesos(int $cents): float
    {
        return $cents / 100;
    }

    /** round(a × b ÷ c) on integers; half away from zero, or half toward zero when $halfDown. */
    private static function mulDivRound(int $a, int $b, int $c, bool $halfDown = false): int
    {
        $num = $a * $b;
        $sign = $num < 0 ? -1 : 1;
        $abs = abs($num);
        $q = intdiv($abs, $c);
        $r = $abs % $c;
        $twice = $r * 2;
        if ($twice > $c || ($twice === $c && ! $halfDown)) {
            $q++;
        }

        return $sign * $q;
    }
}
