<?php

namespace App\Services\Reports;

use Carbon\Carbon;

final class ReportFormatter
{
    public static function format(mixed $value, string $format): string
    {
        if ($value === null || $value === '') {
            return '—';
        }

        return match ($format) {
            'int', 'minutes' => number_format((int) round((float) $value)),
            'decimal'        => number_format((float) $value, 2),
            'money'          => '₱'.number_format((float) $value, 2),
            'date'           => Carbon::parse($value)->format('F j, Y'),
            default          => (string) $value,
        };
    }
}
