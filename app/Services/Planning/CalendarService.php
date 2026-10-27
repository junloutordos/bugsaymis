<?php

namespace App\Services\Planning;

use App\Models\Planning\CalendarActivity;
use App\Models\Planning\CalendarActivityDate;
use App\Models\SchoolCalendarEvent;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/** Read-side rules of the Calendar of Activities: date normalising, conflict lookup, warnings. */
class CalendarService
{
    /** @return list<string> unique, sorted Y-m-d */
    public function normalizeDates(array $dates): array
    {
        return collect($dates)
            ->filter()
            ->map(fn ($d) => Carbon::parse($d)->format('Y-m-d'))
            ->unique()
            ->sort()
            ->values()
            ->all();
    }

    /**
     * Active calendar entries that already hold any of $dates. Cancelled entries and entries the
     * Planning Office flagged `allows_concurrent` never conflict. Each returned activity carries a
     * `conflict_dates` attribute (the overlapping dates only).
     *
     * @param  list<int>  $ignoreIds
     * @return Collection<int, CalendarActivity>
     */
    public function conflicts(array $dates, array $ignoreIds = [], bool $locking = false): Collection
    {
        $dates = $this->normalizeDates($dates);
        if (! $dates) {
            return collect();
        }

        $rows = CalendarActivityDate::query()
            ->join('calendar_activities as a', 'a.id', '=', 'calendar_activity_dates.calendar_activity_id')
            ->whereIn('calendar_activity_dates.date', $dates)
            ->where('a.status', '<>', 'cancelled')
            ->where('a.allows_concurrent', false)
            ->when($ignoreIds, fn ($q) => $q->whereNotIn('a.id', $ignoreIds))
            ->orderBy('calendar_activity_dates.date')
            ->when($locking, fn ($q) => $q->lockForUpdate()) // a current read, never a stale snapshot
            ->get(['calendar_activity_dates.calendar_activity_id', 'calendar_activity_dates.date']);

        $activities = CalendarActivity::whereIn('id', $rows->pluck('calendar_activity_id')->unique())->get()->keyBy('id');

        return $rows->groupBy('calendar_activity_id')->map(function ($group, $id) use ($activities) {
            $activity = $activities[$id];
            $activity->setAttribute('conflict_dates', $group->map(fn ($r) => $r->date->format('Y-m-d'))->all());

            return $activity;
        })->values();
    }

    /**
     * Soft warnings (never blocking): weekends and holidays/suspensions on the school calendar.
     *
     * @return list<array{date:string,type:string,label:string}>
     */
    public function warnings(array $dates): array
    {
        $dates = $this->normalizeDates($dates);
        $out = [];

        foreach ($dates as $d) {
            if (Carbon::parse($d)->isWeekend()) {
                $out[] = ['date' => $d, 'type' => 'weekend', 'label' => 'Weekend'];
            }
        }

        SchoolCalendarEvent::whereIn('date', $dates)->orderBy('date')->get()->each(function ($e) use (&$out) {
            $out[] = ['date' => Carbon::parse($e->date)->format('Y-m-d'), 'type' => $e->event_type, 'label' => $e->title];
        });

        usort($out, fn ($a, $b) => strcmp($a['date'], $b['date']));

        return $out;
    }

    /** Mon–Fri only (CSC work week). */
    public function addWorkingDays(CarbonInterface $from, int $days): Carbon
    {
        $d = Carbon::instance($from);
        while ($days > 0) {
            $d = $d->addDay();
            if (! $d->isWeekend()) {
                $days--;
            }
        }

        return $d;
    }
}
