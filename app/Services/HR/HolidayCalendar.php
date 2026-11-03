<?php

namespace App\Services\HR;

use App\Models\HR\Holiday;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Single answer to "which holiday applies on this date?" for the DTR and its prints,
 * honoring yearly repeats (is_recurring) and partial-day coverage.
 */
class HolidayCalendar
{
    /** Higher wins when several holidays share a date. */
    private const TYPE_PRIORITY = [
        'regular'             => 4,
        'special_non_working' => 3,
        'work_suspension'     => 2,
        'special_working'     => 1,
        'local'               => 0,
    ];

    /**
     * The effective holiday per date in [$from, $to] for an employee of the given emp_category,
     * keyed Y-m-d. Dates with no holiday for them are absent. A blank/unknown category only
     * receives holidays that apply to everyone.
     *
     * @return Collection<string, Holiday>
     */
    public function forRange(string $from, string $to, ?string $empCategory): Collection
    {
        $rows = Holiday::where('is_active', true)
            ->where(function ($q) use ($from, $to) {
                $q->whereBetween('holiday_date', [$from, $to])
                    ->orWhere(fn ($r) => $r->where('is_recurring', true)->where('holiday_date', '<=', $to));
            })
            ->get()
            ->filter(fn (Holiday $h) => $h->appliesToEmployee($empCategory));

        $out = collect();
        if ($rows->isEmpty()) {
            return $out;
        }

        for ($d = Carbon::parse($from); $d->lte(Carbon::parse($to)); $d->addDay()) {
            $date = $d->toDateString();
            $pick = $this->pick($rows->filter(fn (Holiday $h) => $h->appliesOn($date)), $date);
            if ($pick) {
                $out->put($date, $pick);
            }
        }

        return $out;
    }

    public function forDate(string $date, ?string $empCategory): ?Holiday
    {
        return $this->forRange($date, $date, $empCategory)->get($date);
    }

    /**
     * Whole-day closures first (by type), then the widest partial window, then rows that don't
     * excuse work at all. Within a type an exact-date row beats a yearly repeat of an older row,
     * and then the more generous (whole-day, else widest) window wins — two windows are never combined.
     *
     * @param  Collection<int, Holiday>  $candidates
     */
    private function pick(Collection $candidates, string $date): ?Holiday
    {
        if ($candidates->isEmpty()) {
            return null;
        }

        $perType = $candidates->groupBy('type')->map(
            fn (Collection $rows) => $rows->sort(function (Holiday $a, Holiday $b) use ($date) {
                $rank = fn (Holiday $h) => [
                    Carbon::parse($h->holiday_date)->toDateString() === $date,
                    ! $h->isPartial(),
                    self::width($h),
                ];

                return $rank($b) <=> $rank($a);
            })->first()
        );

        return $perType->sort(function (Holiday $a, Holiday $b) {
            return [$b->excusesWork(), ! $b->isPartial(), self::width($b), self::TYPE_PRIORITY[$b->type] ?? 0]
                <=> [$a->excusesWork(), ! $a->isPartial(), self::width($a), self::TYPE_PRIORITY[$a->type] ?? 0];
        })->first();
    }

    private static function width(Holiday $h): int
    {
        $w = $h->window();

        return $w ? $w[1] - $w[0] : 0;
    }

    /**
     * Fit a no-work window onto one employee's working day.
     *
     * All values are minutes from midnight. $in/$out are the schedule's time-in/out and
     * [$lunchStart, $lunchEnd] its lunch break. Returns null when the window leaves the
     * day untouched, otherwise:
     *
     *  - fully      the window covers the entire working day (behaves like a whole-day holiday)
     *  - in         new expected time-in when the window opens the day, else null
     *  - out        new expected time-out when the window closes the day, else null
     *  - excused / required / full_required   working minutes (lunch excluded)
     *
     * A boundary that would land inside lunch snaps to the lunch edge: work resumes at
     * lunch end, or stops at lunch start. A window strictly inside the day only shrinks
     * the required minutes; late/undertime boundaries stay as scheduled.
     *
     * @param  array{0:int, 1:int}  $window
     * @return array{fully:bool, in:?int, out:?int, excused:int, required:int, full_required:int}|null
     */
    public static function fit(array $window, int $in, int $out, int $lunchStart, int $lunchEnd): ?array
    {
        if ($out <= $in) {
            return null;
        }

        [$ws, $we] = $window;
        $s = max($ws, $in);
        $e = min($we, $out);
        if ($e <= $s) {
            return null;
        }

        $lunch = max(0, min($lunchEnd, $out) - max($lunchStart, $in));
        $full  = ($out - $in) - $lunch;

        $excused = ($e - $s) - max(0, min($e, $lunchEnd) - max($s, $lunchStart));
        if ($excused <= 0) {
            return null;
        }

        $required = $full - $excused;
        $fit = [
            'fully'         => $required <= 0,
            'in'            => null,
            'out'           => null,
            'excused'       => $excused,
            'required'      => max(0, $required),
            'full_required' => $full,
        ];
        if ($fit['fully']) {
            return $fit;
        }

        if ($ws <= $in) {
            $fit['in'] = ($we >= $lunchStart && $we <= $lunchEnd) ? $lunchEnd : $we;
        } elseif ($we >= $out) {
            $fit['out'] = ($ws >= $lunchStart && $ws <= $lunchEnd) ? $lunchStart : $ws;
        }

        return $fit;
    }
}
