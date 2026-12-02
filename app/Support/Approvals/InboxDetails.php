<?php

namespace App\Support\Approvals;

use Carbon\Carbon;
use Carbon\CarbonInterface;

/** One way of writing the dates, ranges, times and key facts shown on an Approvals Inbox row and its printout. */
class InboxDetails
{
    private const MAX_ROWS = 4;

    private static function parse(mixed $v): ?CarbonInterface
    {
        if ($v instanceof \DateTimeInterface) {
            return Carbon::instance($v);
        }
        // No digit means Carbon would read it relatively ("tomorrow") or not at all: not a stored date.
        if (! is_string($v) || ! preg_match('/\d/', $v)) {
            return null;
        }
        try {
            return Carbon::parse($v);
        } catch (\Throwable) {
            return null;
        }
    }

    /** "Dec 3, 2026"; an unreadable value is returned as stored. */
    public static function date(mixed $v): ?string
    {
        return self::parse($v)?->format('M j, Y') ?? (is_string($v) && $v !== '' ? $v : null);
    }

    public static function ymd(mixed $v): ?string
    {
        return self::parse($v)?->format('Y-m-d');
    }

    public static function range(mixed $from, mixed $to): ?string
    {
        $a = self::parse($from);
        $b = self::parse($to);
        if (! $a || ! $b) {
            return self::date($from) ?? self::date($to);
        }
        if ($a->isSameDay($b)) {
            return $a->format('M j, Y');
        }
        if ($a->year !== $b->year) {
            return $a->format('M j, Y').' – '.$b->format('M j, Y');
        }

        return $a->format('M j').' – '.($a->month === $b->month ? $b->format('j, Y') : $b->format('M j, Y'));
    }

    /** Separate dates are listed one by one — never collapsed into a range that would imply the days between. */
    public static function dates(array $list, int $max = 6): ?string
    {
        $list = array_values(array_filter($list));
        if ($list === []) {
            return null;
        }
        usort($list, fn ($x, $y) => (string) self::ymd($x) <=> (string) self::ymd($y));
        $shown = implode(', ', array_map(fn ($d) => self::date($d), array_slice($list, 0, $max)));

        return count($list) > $max ? $shown.' +'.(count($list) - $max).' more' : $shown;
    }

    public static function time(mixed $v): ?string
    {
        return self::parse($v)?->format('g:i A') ?? (is_string($v) && $v !== '' ? $v : null);
    }

    public static function timeRange(mixed $from, mixed $to): ?string
    {
        $parts = array_filter([self::time($from), self::time($to)]);

        return $parts === [] ? null : implode(' – ', $parts);
    }

    /** @return list<array{label: string, value: string}> the first four facts that have a value */
    public static function rows(array $pairs): array
    {
        $rows = [];
        foreach ($pairs as $label => $value) {
            $value = trim((string) $value);
            if ($value !== '' && $value !== '—') {
                $rows[] = ['label' => $label, 'value' => $value];
            }
        }

        return array_slice($rows, 0, self::MAX_ROWS);
    }
}
