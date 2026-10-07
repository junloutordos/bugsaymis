<?php

namespace App\Services\HomeroomAttendance;

use App\Models\ClassRecord\SchoolYearQuarter;
use Illuminate\Support\Collection;

/**
 * Buckets homeroom attendance dates into the school year's quarters using the
 * Quarter Calendar (school_year_quarters) — the same source WAT and Class
 * Record use. Homeroom tables carry no quarter column; the quarter is always
 * derived from the date.
 *
 * Bucket 0 means "unassigned": no quarter range contains the date (or the
 * school year has no Quarter Calendar yet). Overlap handling mirrors
 * SchoolYearQuarter::quarterForDate() — a null boundary is open-ended and the
 * latest matching quarter wins.
 */
class QuarterService
{
    public const UNASSIGNED = 0;

    /** @return Collection<int, SchoolYearQuarter> */
    public function ranges(int $schoolYearId): Collection
    {
        return SchoolYearQuarter::where('school_year_id', $schoolYearId)->orderBy('quarter')->get();
    }

    public function bucket(Collection $ranges, string $date): int
    {
        $match = $ranges
            ->filter(fn (SchoolYearQuarter $r) => ($r->start_date === null || $r->start_date->toDateString() <= $date)
                && ($r->end_date === null || $r->end_date->toDateString() >= $date))
            ->max('quarter');

        return (int) ($match ?? self::UNASSIGNED);
    }

    /**
     * Quarter to open by default: today's quarter, else the unassigned bucket
     * when no calendar exists, else the latest quarter that has data, else 1.
     *
     * @param  array<int>  $bucketsWithData
     */
    public function defaultQuarter(Collection $ranges, array $bucketsWithData): int
    {
        $today = $this->bucket($ranges, now()->toDateString());
        if ($today !== self::UNASSIGNED) {
            return $today;
        }

        if ($ranges->isEmpty()) {
            return self::UNASSIGNED;
        }

        $withData = collect($bucketsWithData)->filter(fn ($q) => $q >= 1)->max();

        return (int) ($withData ?? 1);
    }

    public function requested(?string $value, Collection $ranges, array $bucketsWithData): int
    {
        if ($value !== null && in_array((int) $value, [0, 1, 2, 3, 4], true) && $value !== '') {
            return (int) $value;
        }

        return $this->defaultQuarter($ranges, $bucketsWithData);
    }

    /**
     * Tab descriptors for the UI: Q1–Q4 always; Unassigned only when there is
     * something in it or the school year has no calendar at all.
     *
     * @param  array<int>  $bucketsWithData
     */
    public function tabs(Collection $ranges, array $bucketsWithData): array
    {
        $byQuarter = $ranges->keyBy('quarter');
        $tabs = [];
        foreach ([1, 2, 3, 4] as $q) {
            $range = $byQuarter->get($q);
            $tabs[] = [
                'quarter'    => $q,
                'label'      => "Q{$q}",
                'start_date' => $range?->start_date?->toDateString(),
                'end_date'   => $range?->end_date?->toDateString(),
                'configured' => $range !== null,
                'has_data'   => in_array($q, $bucketsWithData, true),
            ];
        }

        if ($ranges->isEmpty() || in_array(self::UNASSIGNED, $bucketsWithData, true)) {
            $tabs[] = [
                'quarter'    => self::UNASSIGNED,
                'label'      => 'Unassigned',
                'start_date' => null,
                'end_date'   => null,
                'configured' => false,
                'has_data'   => in_array(self::UNASSIGNED, $bucketsWithData, true),
            ];
        }

        return $tabs;
    }

    public function label(int $quarter): string
    {
        return $quarter === self::UNASSIGNED ? 'Unassigned dates' : "Quarter {$quarter}";
    }
}
