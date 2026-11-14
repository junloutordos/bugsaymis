<?php

namespace App\Services\Calendar;

use App\Models\Calendar\CalendarEvent;
use Illuminate\Support\Carbon;

/** Converts between CalendarEvent and Google's event resource (arrays). */
class GoogleEventMapper
{
    public function toGoogle(CalendarEvent $event): array
    {
        $tz = config('app.timezone');

        if ($event->all_day) {
            $start = ['date' => $event->starts_at->toDateString()];
            $end = ['date' => $event->ends_at->toDateString()];
        } else {
            $start = ['dateTime' => $event->starts_at->copy()->setTimezone($tz)->format('Y-m-d\TH:i:sP'), 'timeZone' => $tz];
            $end = ['dateTime' => $event->ends_at->copy()->setTimezone($tz)->format('Y-m-d\TH:i:sP'), 'timeZone' => $tz];
        }

        return [
            'summary' => $event->title,
            'description' => $event->description,
            'location' => $event->location,
            'start' => $start,
            'end' => $end,
        ];
    }

    /**
     * Attributes for a CalendarEvent from a Google event. A cancelled event carries only `cancelled => true`
     * plus its id (Google omits the rest in incremental syncs).
     *
     * @return array<string,mixed>
     */
    public function fromGoogle(array $g): array
    {
        $base = [
            'google_event_id' => $g['id'],
            'google_etag' => $g['etag'] ?? null,
            'google_updated_at' => isset($g['updated']) ? Carbon::parse($g['updated'])->setTimezone(config('app.timezone')) : null,
        ];

        if (($g['status'] ?? '') === 'cancelled') {
            return $base + ['cancelled' => true];
        }

        $tz = config('app.timezone');
        $allDay = isset($g['start']['date']);
        $parse = fn (array $p) => isset($p['date'])
            ? Carbon::parse($p['date'], $tz)->startOfDay()
            : Carbon::parse($p['dateTime'])->setTimezone($tz);

        return $base + [
            'cancelled' => false,
            'title' => trim((string) ($g['summary'] ?? '')) !== '' ? mb_substr(trim($g['summary']), 0, 200) : '(No title)',
            'description' => $g['description'] ?? null,
            'location' => isset($g['location']) ? mb_substr((string) $g['location'], 0, 255) : null,
            'starts_at' => $parse($g['start']),
            'ends_at' => $parse($g['end']),
            'all_day' => $allDay,
            'recurring' => isset($g['recurringEventId']),
        ];
    }
}
