<?php

namespace App\Services\Payroll\Workbench;

/**
 * Philippine pesos in words, in the accountant's wording:
 * "Two Million Three Hundred Sixty Four Thousand and Six Hundred Forty Two Pesos and 34/100 only".
 * The "and" goes before the last group when a larger group precedes it. Centavos are split in
 * integer arithmetic so float error never changes them.
 */
class PayrollAmountInWords
{
    private const ONES = ['', 'One', 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven', 'Eight', 'Nine', 'Ten', 'Eleven', 'Twelve',
        'Thirteen', 'Fourteen', 'Fifteen', 'Sixteen', 'Seventeen', 'Eighteen', 'Nineteen'];

    private const TENS = ['', '', 'Twenty', 'Thirty', 'Forty', 'Fifty', 'Sixty', 'Seventy', 'Eighty', 'Ninety'];

    private const SCALES = [1_000_000_000 => 'Billion', 1_000_000 => 'Million', 1_000 => 'Thousand'];

    public static function pesos(float $amount): string
    {
        $cents = (int) round($amount * 100);
        $neg = $cents < 0;
        $cents = abs($cents);
        $whole = intdiv($cents, 100);
        $frac = $cents % 100;

        $words = $whole === 0 ? 'Zero' : self::spell($whole);
        $out = $words.' '.($whole === 1 ? 'Peso' : 'Pesos').' and '.str_pad((string) $frac, 2, '0', STR_PAD_LEFT).'/100 only';

        return ($neg ? 'Negative ' : '').$out;
    }

    private static function spell(int $n): string
    {
        $parts = [];
        foreach (self::SCALES as $size => $label) {
            if ($n >= $size) {
                $parts[] = self::below1000(intdiv($n, $size)).' '.$label;
                $n %= $size;
            }
        }
        if ($n > 0) {
            $last = self::below1000($n);
            $parts[] = $parts ? 'and '.$last : $last;
        }

        return implode(' ', $parts);
    }

    private static function below1000(int $n): string
    {
        $w = [];
        if ($n >= 100) {
            $w[] = self::ONES[intdiv($n, 100)].' Hundred';
            $n %= 100;
        }
        if ($n >= 20) {
            $w[] = self::TENS[intdiv($n, 10)];
            $n %= 10;
        }
        if ($n > 0) {
            $w[] = self::ONES[$n];
        }

        return implode(' ', $w);
    }
}
