<?php

namespace App\Support\HR;

use Illuminate\Support\Collection;

/**
 * CSC MC 23 s.1998 — habitual tardiness: 10+ late days in a month, repeated in either
 *   (a) 2+ months within the same CSC administrative semester (Jan–Jun or Jul–Dec), or
 *   (b) 2 consecutive calendar months, regardless of semester boundary.
 * Pure logic only — the caller supplies the months that already meet the 10-day threshold
 * for one employee in one year.
 */
final class HabitualTardinessQuery
{
    /**
     * @param  Collection<int, array{month: int, days_late: int}>  $monthlyDaysLate
     * @return array{flagged: bool, trigger: ?string, qualifying_months: list<int>}
     */
    public static function evaluate(Collection $monthlyDaysLate): array
    {
        $months = $monthlyDaysLate->pluck('month')->sort()->values();

        if ($months->count() < 2) {
            return ['flagged' => false, 'trigger' => null, 'qualifying_months' => $months->all()];
        }

        if (self::hasConsecutivePair($months)) {
            return ['flagged' => true, 'trigger' => 'consecutive', 'qualifying_months' => $months->all()];
        }

        if (self::hasSameSemesterPair($months)) {
            return ['flagged' => true, 'trigger' => 'semester', 'qualifying_months' => $months->all()];
        }

        return ['flagged' => false, 'trigger' => null, 'qualifying_months' => $months->all()];
    }

    private static function hasConsecutivePair(Collection $sortedMonths): bool
    {
        return $sortedMonths->values()
            ->contains(fn ($m, $i) => $i > 0 && $m === $sortedMonths[$i - 1] + 1);
    }

    private static function hasSameSemesterPair(Collection $sortedMonths): bool
    {
        $semester = fn (int $m) => $m <= 6 ? 1 : 2;

        return $sortedMonths->groupBy($semester)->contains(fn ($group) => $group->count() >= 2);
    }
}
