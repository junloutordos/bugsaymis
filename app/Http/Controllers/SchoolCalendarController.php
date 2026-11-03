<?php

namespace App\Http\Controllers;

use App\Models\HomeroomAttendance\AttendanceCutExemption;
use App\Models\SchoolCalendarEvent;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;

class SchoolCalendarController extends Controller
{
    // ── GET /academic-calendar ──────────────────────────────────────────────────

    public function index(Request $request)
    {
        $year = (int) $request->query('year', now()->year);

        $events = SchoolCalendarEvent::whereYear('date', $year)
            ->orderBy('date')
            ->get(['id', 'date', 'event_type', 'grade_level', 'start_time', 'end_time', 'title', 'holiday_id']);

        $exemptions = AttendanceCutExemption::whereYear('date', $year)
            ->orderBy('date')
            ->get(['id', 'date', 'grade_level', 'reason']);

        return Inertia::render('SchoolCalendar/Index', [
            'year'       => $year,
            'events'     => $events,
            'exemptions' => $exemptions,
        ]);
    }

    // ── POST /academic-calendar ─────────────────────────────────────────────────

    public function store(Request $request)
    {
        $data = $request->validate([
            'date'        => ['required', 'date'],
            'event_type'  => ['required', 'in:holiday,suspension'],
            'grade_level' => ['nullable', 'integer', 'between:7,12'],
            // A time window makes it a partial-day suspension; only classes inside it are suspended.
            'start_time'  => ['nullable', 'date_format:H:i', 'required_with:end_time', 'prohibited_if:event_type,holiday'],
            'end_time'    => ['nullable', 'date_format:H:i', 'required_with:start_time', 'after:start_time', 'prohibited_if:event_type,holiday'],
            'title'       => ['required', 'string', 'max:255'],
        ]);

        SchoolCalendarEvent::create([...$data, 'created_by' => Auth::id()]);

        return back()->with('success', 'Calendar event added.');
    }

    // ── DELETE /academic-calendar/{event} ───────────────────────────────────────

    public function destroy(SchoolCalendarEvent $event)
    {
        // Recorded automatically from an HR work suspension: it would just come back on the
        // next save, so it is changed or removed from HR > Holidays instead.
        if ($event->holiday_id) {
            return back()->with('error', 'This entry is recorded from an HR work suspension. Change or remove it in HR > Holidays.');
        }

        $event->delete();

        return back()->with('success', 'Calendar event removed.');
    }
}
