<?php

namespace App\Services\HR;

use App\Models\HR\Holiday;
use App\Models\SchoolCalendarEvent;

/**
 * Keeps the Academic Calendar in step with HR work suspensions that involve teachers.
 *
 * A work suspension whose audience includes teaching staff (see Holiday::suspendsClasses())
 * is recorded as a campus-wide class suspension on the same date and time window, linked
 * through school_calendar_events.holiday_id. Changing the suspension updates the entry;
 * deactivating it, narrowing it to non-teaching staff, or deleting it removes the entry.
 */
class WorkSuspensionCalendarSync
{
    /** Window covered by 'am' / 'pm' coverage, as the calendar stores plain clock times. */
    private const AM = ['00:00', '12:00'];
    private const PM = ['12:00', '23:59'];

    public function sync(Holiday $holiday, ?int $actingUserId): void
    {
        if (! $holiday->suspendsClasses()) {
            SchoolCalendarEvent::where('holiday_id', $holiday->id)->delete();

            return;
        }

        [$start, $end] = match ($holiday->coverage) {
            Holiday::COVERAGE_AM    => self::AM,
            Holiday::COVERAGE_PM    => self::PM,
            Holiday::COVERAGE_RANGE => [$holiday->start_time, $holiday->end_time],
            default                 => [null, null],
        };

        $event = SchoolCalendarEvent::firstOrNew(['holiday_id' => $holiday->id]);
        $event->fill([
            'date'        => $holiday->holiday_date,
            'event_type'  => 'suspension',
            'grade_level' => null,
            'start_time'  => $start,
            'end_time'    => $end,
            'title'       => $holiday->name,
        ]);
        if (! $event->exists) {
            $event->created_by = $actingUserId;
        }
        $event->save();
    }
}
