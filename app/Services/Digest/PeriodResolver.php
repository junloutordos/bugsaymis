<?php

namespace App\Services\Digest;

use App\Models\FacultyLoading\SchoolYear;
use Carbon\CarbonImmutable;

/**
 * Works out which period a digest type has just closed and when it should go out.
 * All arithmetic is in Asia/Manila. A due period can still be sent for CATCH_UP_DAYS
 * after its send time (a missed run recovers), but never later, so switching a type
 * on mid-month never blasts a stale report.
 */
class PeriodResolver
{
    public const TZ = 'Asia/Manila';
    public const CATCH_UP_DAYS = 3;

    public function closedPeriod(string $typeKey, CarbonImmutable $now): ?DigestPeriod
    {
        return $this->resolve($typeKey, $now)['period'] ?? null;
    }

    public function isDue(string $typeKey, CarbonImmutable $now): bool
    {
        $now = $now->setTimezone(self::TZ);
        $sendAt = $this->resolve($typeKey, $now)['sendAt'] ?? null;

        return $sendAt !== null
            && $now->greaterThanOrEqualTo($sendAt)
            && $now->lessThan($sendAt->addDays(self::CATCH_UP_DAYS));
    }

    /** When this type will next go out after $now, or null when it cannot be known (no school year defined yet). */
    public function nextSendAt(string $typeKey, CarbonImmutable $now): ?CarbonImmutable
    {
        $now = $now->setTimezone(self::TZ);

        return match ($typeKey) {
            'daily' => $this->nextDaily($now),
            'weekly' => $this->nextAfter($now->startOfWeek(CarbonImmutable::MONDAY)->setTime(7, 0), $now, fn ($t) => $t->addWeek()),
            'monthly' => $this->nextAfter($now->startOfMonth()->setTime(7, 30), $now, fn ($t) => $t->addMonthNoOverflow()->startOfMonth()->setTime(7, 30)),
            'quarterly' => $this->nextSchoolYearSend($now, true),
            'annual' => $this->nextSchoolYearSend($now, false),
            default => null,
        };
    }

    private function nextAfter(CarbonImmutable $t, CarbonImmutable $now, callable $advance): CarbonImmutable
    {
        return $t->greaterThan($now) ? $t : $advance($t);
    }

    private function nextDaily(CarbonImmutable $now): CarbonImmutable
    {
        $t = $now->startOfDay()->setTime(7, 0);
        if ($t->lessThanOrEqualTo($now)) {
            $t = $t->addDay();
        }
        while ($t->isWeekend()) {
            $t = $t->addDay();
        }

        return $t;
    }

    private function nextSchoolYearSend(CarbonImmutable $now, bool $quarters): ?CarbonImmutable
    {
        $best = null;
        $years = SchoolYear::whereNotNull('start_date')->whereNotNull('end_date')
            ->whereDate('end_date', '>=', $now->toDateString())->get();

        foreach ($years as $year) {
            $ends = $quarters
                ? array_column($this->quartersOf($year), 'end')
                : [CarbonImmutable::parse($year->end_date->toDateString(), self::TZ)];
            foreach ($ends as $end) {
                $sendAt = $end->addDay()->setTime(8, 0);
                if ($sendAt->greaterThan($now) && ($best === null || $sendAt->lessThan($best))) {
                    $best = $sendAt;
                }
            }
        }

        return $best;
    }

    /** @return array<int,array{start:CarbonImmutable,end:CarbonImmutable,number:int}> */
    private function quartersOf(SchoolYear $year): array
    {
        $yearStart = CarbonImmutable::parse($year->start_date->toDateString(), self::TZ);
        $yearEnd = CarbonImmutable::parse($year->end_date->toDateString(), self::TZ);

        $quarters = [];
        for ($q = 0; $q < 4; $q++) {
            $start = $yearStart->addMonthsNoOverflow(3 * $q);
            $end = $q === 3 ? $yearEnd : $yearStart->addMonthsNoOverflow(3 * ($q + 1))->subDay();
            if ($end->greaterThan($yearEnd)) {
                $end = $yearEnd;
            }
            if ($start->lessThanOrEqualTo($end)) {
                $quarters[] = ['start' => $start, 'end' => $end, 'number' => $q + 1];
            }
        }

        return $quarters;
    }

    /** @return array{period: DigestPeriod, sendAt: CarbonImmutable}|null */
    private function resolve(string $typeKey, CarbonImmutable $now): ?array
    {
        $now = $now->setTimezone(self::TZ);
        $today = $now->startOfDay();

        return match ($typeKey) {
            'daily' => $this->daily($today),
            'weekly' => $this->weekly($today),
            'monthly' => $this->monthly($today),
            'quarterly' => $this->quarterly($today),
            'annual' => $this->annual($today),
            default => null,
        };
    }

    private function daily(CarbonImmutable $today): ?array
    {
        if ($today->isWeekend()) {
            return null;
        }
        // Monday covers Friday through Sunday, so nothing published over the weekend is missed. The label is
        // the day the briefing arrives; period_start is unchanged, so an edition already sent is not repeated.
        $start = $today->isMonday() ? $today->subDays(3) : $today->subDay();

        return [
            'period' => new DigestPeriod($start, $today->subDay(), $today->format('D j M Y')),
            'sendAt' => $today->setTime(7, 0),
        ];
    }

    private function weekly(CarbonImmutable $today): array
    {
        $monday = $today->startOfWeek(CarbonImmutable::MONDAY);
        $start = $monday->subDays(7);
        $end = $monday->subDay();

        return [
            'period' => new DigestPeriod($start, $end, $this->rangeLabel($start, $end)),
            'sendAt' => $monday->setTime(7, 0),
        ];
    }

    private function monthly(CarbonImmutable $today): array
    {
        $first = $today->startOfMonth();
        $start = $first->subMonthNoOverflow()->startOfMonth();

        return [
            'period' => new DigestPeriod($start, $first->subDay(), $start->format('F Y')),
            'sendAt' => $first->setTime(7, 30),
        ];
    }

    private function annual(CarbonImmutable $today): ?array
    {
        $year = SchoolYear::whereNotNull('start_date')->whereNotNull('end_date')
            ->whereDate('end_date', '<', $today->toDateString())
            ->orderByDesc('end_date')->first();
        if (! $year) {
            return null;
        }

        $start = CarbonImmutable::parse($year->start_date->toDateString(), self::TZ);
        $end = CarbonImmutable::parse($year->end_date->toDateString(), self::TZ);

        return [
            'period' => new DigestPeriod($start, $end, 'SY '.$year->name),
            'sendAt' => $end->addDay()->setTime(8, 0),
        ];
    }

    /** Quarters are consecutive 3-month blocks counted from the school year's start; Quarter 4 runs to its end date. */
    private function quarterly(CarbonImmutable $today): ?array
    {
        $years = SchoolYear::whereNotNull('start_date')->whereNotNull('end_date')
            ->whereDate('start_date', '<=', $today->toDateString())
            ->orderByDesc('start_date')->limit(2)->get();

        $best = null;
        foreach ($years as $year) {
            foreach ($this->quartersOf($year) as $q) {
                if ($q['end']->greaterThanOrEqualTo($today)) {
                    continue;
                }
                if ($best === null || $q['end']->greaterThan($best['period']->end)) {
                    $best = [
                        'period' => new DigestPeriod($q['start'], $q['end'], 'SY '.$year->name.' · Quarter '.$q['number']),
                        'sendAt' => $q['end']->addDay()->setTime(8, 0),
                    ];
                }
            }
        }

        return $best;
    }

    private function rangeLabel(CarbonImmutable $start, CarbonImmutable $end): string
    {
        return $start->format('j M').' – '.$end->format('j M Y');
    }
}
