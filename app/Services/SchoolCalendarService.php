<?php

namespace App\Services;

use App\Models\SchoolCalendarEvent;
use Carbon\CarbonImmutable;
use RuntimeException;

/**
 * Whether a given date is an actual school day — no holiday/suspension
 * flagged campus-wide or for the given grade level. Used to stop the
 * schedule-driven subject-attendance sync from creating attendance dates
 * on days classes didn't happen, and to keep the monthly Record on
 * Attendance and Punctuality's school-days count honest.
 */
class SchoolCalendarService
{
    public function isSchoolDay(string $date, ?int $gradeLevel = null): bool
    {
        if (CarbonImmutable::parse($date)->isWeekend()) {
            return false;
        }

        // Only a whole-day event closes the day; a time-windowed suspension leaves the rest of it open.
        return ! SchoolCalendarEvent::where('date', $date)
            ->whereNull('start_time')
            ->where(function ($query) use ($gradeLevel) {
                $query->whereNull('grade_level');
                if ($gradeLevel !== null) {
                    $query->orWhere('grade_level', $gradeLevel);
                }
            })
            ->exists();
    }

    /**
     * Bulk form of isSchoolDay() for a set of dates (one query) — the subset
     * of $dates that are NOT school days (weekend, campus-wide or grade-level
     * holiday/suspension).
     *
     * @param  array<int, string>  $dates  Y-m-d
     * @return array<int, string>
     */
    public function nonSchoolDays(array $dates, ?int $gradeLevel = null): array
    {
        if ($dates === []) {
            return [];
        }

        $closed = SchoolCalendarEvent::whereIn('date', $dates)
            ->whereNull('start_time')
            ->where(function ($query) use ($gradeLevel) {
                $query->whereNull('grade_level');
                if ($gradeLevel !== null) {
                    $query->orWhere('grade_level', $gradeLevel);
                }
            })
            ->get(['date'])
            ->map(fn ($event) => CarbonImmutable::parse($event->date)->toDateString())
            ->all();

        return array_values(array_filter(
            array_unique($dates),
            fn (string $date) => CarbonImmutable::parse($date)->isWeekend() || in_array($date, $closed, true),
        ));
    }

    /**
     * Find the next weekday on which every requested grade has classes.
     * Campus-wide and grade-specific academic-calendar events are respected.
     *
     * @param array<int,int> $gradeLevels
     */
    public function nextSchoolDayAfter(string $date, array $gradeLevels = [7, 8, 9, 10, 11, 12], ?string $notAfter = null): string
    {
        $candidate = CarbonImmutable::parse($date)->addDay();
        $limit = $notAfter
            ? CarbonImmutable::parse($notAfter)
            : $candidate->addDays(45);

        while ($candidate->lessThanOrEqualTo($limit)) {
            if (! $candidate->isWeekend()) {
                $events = SchoolCalendarEvent::whereDate('date', $candidate->toDateString())
                    ->whereNull('start_time')
                    ->get(['grade_level']);

                $campusClosed = $events->contains(fn ($event) => $event->grade_level === null);
                $closedGrades = $events->pluck('grade_level')->filter()->map(fn ($grade) => (int) $grade)->all();

                if (! $campusClosed && array_intersect($gradeLevels, $closedGrades) === []) {
                    return $candidate->toDateString();
                }
            }

            $candidate = $candidate->addDay();
        }

        throw new RuntimeException('No common school day was found within the academic term.');
    }

    /**
     * Partial-day suspension windows for the given dates (campus-wide and the grade's own), keyed by date.
     * Whole-day events are not windows — see isSchoolDay().
     *
     * @param  array<int, string>  $dates  Y-m-d
     * @return array<string, list<array{start:string, end:string, title:string}>>
     */
    public function windowsFor(array $dates, ?int $gradeLevel = null): array
    {
        if ($dates === []) {
            return [];
        }

        $out = [];
        $events = SchoolCalendarEvent::whereIn('date', array_values(array_unique($dates)))
            ->whereNotNull('start_time')->whereNotNull('end_time')
            ->where(function ($query) use ($gradeLevel) {
                $query->whereNull('grade_level');
                if ($gradeLevel !== null) {
                    $query->orWhere('grade_level', $gradeLevel);
                }
            })
            ->get(['date', 'start_time', 'end_time', 'title']);

        foreach ($events as $event) {
            $out[CarbonImmutable::parse($event->date)->toDateString()][] = [
                'start' => self::clock($event->start_time), 'end' => self::clock($event->end_time), 'title' => (string) $event->title,
            ];
        }

        return $out;
    }

    /** True when the class slot overlaps any of the day's suspension windows. A slot without times is never suspended. */
    public static function slotSuspended(?string $start, ?string $end, array $windows): bool
    {
        if (! $start || ! $end) {
            return false;
        }
        [$start, $end] = [self::clock($start), self::clock($end)];

        foreach ($windows as $w) {
            if ($start < $w['end'] && $end > $w['start']) {
                return true;
            }
        }

        return false;
    }

    /**
     * Every one of the subject's slots that day is suspended (so nothing was held). No slots = unknown, not suspended.
     *
     * @param  array<int, array{0:?string, 1:?string}>  $slots  [start, end] pairs
     */
    public static function allSlotsSuspended(array $slots, array $windows): bool
    {
        if ($slots === [] || $windows === []) {
            return false;
        }
        foreach ($slots as [$start, $end]) {
            if (! self::slotSuspended($start, $end, $windows)) {
                return false;
            }
        }

        return true;
    }

    /** Normalise "H:i" / "H:i:s" so times compare as strings. */
    private static function clock(string $time): string
    {
        return CarbonImmutable::parse($time)->format('H:i:s');
    }
}
