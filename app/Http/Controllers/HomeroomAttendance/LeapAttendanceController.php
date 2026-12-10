<?php

namespace App\Http\Controllers\HomeroomAttendance;

use App\Http\Controllers\Controller;
use App\Models\HomeroomAttendance\ActivityLog;
use App\Services\HomeroomAttendance\LeapAttendanceService;
use App\Services\HomeroomAttendance\RosterService;
use Illuminate\Http\Request;
use Inertia\Inertia;

/** No homeroom permission is required: access is holding the section's LeAP Advising block. */
class LeapAttendanceController extends Controller
{
    public function __construct(
        private LeapAttendanceService $leap,
        private RosterService $roster,
    ) {
    }

    public function index(Request $request)
    {
        $sections = $this->leap->sectionsFor($request->user());
        abort_if($sections->isEmpty(), 403, 'You have no LeAP Advising section.');

        $data = $request->validate(['section' => ['nullable', 'integer'], 'date' => ['nullable', 'date']]);
        $section = isset($data['section']) ? $sections->get((int) $data['section']) : $sections->first();
        abort_unless($section, 403, 'That is not your LeAP section.');

        $sy = $this->roster->currentSchoolYear();
        $date = isset($data['date']) ? date('Y-m-d', strtotime($data['date'])) : $this->leap->lastMeetingDate($section['day']);
        $log = $this->leap->entry($section['id'], $date);
        $records = $log ? $log->records()->get()->keyBy('student_id') : collect();

        $history = ActivityLog::where('is_leap', true)->where('section_id', $section['id'])
            ->whereDate('activity_date', '>=', $sy->start_date)
            ->with('records')->orderByDesc('activity_date')->get();

        return Inertia::render('HomeroomAttendance/Leap', [
            'sections' => $sections->values(),
            'sectionId' => $section['id'],
            'date' => $date,
            'today' => today()->toDateString(),
            'logId' => $log?->id,
            'students' => $this->roster->studentsForSection($section['id'], $sy->id)->map(function ($s) use ($records, $log) {
                $r = $records->get($s->id);

                return [
                    'student_id' => $s->id,
                    'name' => trim("{$s->lastname}, {$s->firstname} {$s->middlename}"),
                    'status' => $r && $r->missedSessions($log) > 0 ? 'absent' : 'present',
                    'remarks' => $r->remarks ?? '',
                    // A Class Admission Slip already resolved this absence, so the row is read-only.
                    'resolved' => $r && ($r->excused_status ?? 'n_a') !== 'n_a',
                ];
            })->values(),
            'history' => $history->map(fn (ActivityLog $l) => [
                'id' => $l->id,
                'date' => $l->activity_date->toDateString(),
                'absent' => $l->records->filter(fn ($r) => $r->missedSessions($l) > 0)->count(),
            ])->values(),
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'section_id' => ['required', 'integer'],
            'date' => ['required', 'date', 'before_or_equal:today'],
            'rows' => ['required', 'array', 'min:1'],
            'rows.*.student_id' => ['required', 'integer'],
            'rows.*.status' => ['required', 'in:present,absent'],
            'rows.*.remarks' => ['nullable', 'string', 'max:255'],
        ]);

        $section = $this->leap->sectionsFor($request->user())->get((int) $data['section_id']);
        abort_unless($section, 403, 'That is not your LeAP section.');

        $sy = $this->roster->currentSchoolYear();
        abort_if($data['date'] < date('Y-m-d', strtotime($sy->start_date)), 422, 'The date must fall within the current school year.');

        $roster = $this->roster->studentsForSection($section['id'], $sy->id)->pluck('id')->all();
        foreach ($data['rows'] as $row) {
            abort_unless(in_array((int) $row['student_id'], $roster, true), 422, 'A student in the list is not on this section\'s roster.');
        }

        $this->leap->save($section, date('Y-m-d', strtotime($data['date'])), $data['rows'], $request->user());

        return redirect()
            ->route('homeroom-attendance.leap.index', ['section' => $section['id'], 'date' => $data['date']])
            ->with('success', 'LeAP attendance saved.');
    }

    public function destroy(Request $request, ActivityLog $log)
    {
        abort_unless($log->is_leap, 404);
        abort_unless($this->leap->sectionsFor($request->user())->has($log->section_id), 403, 'That is not your LeAP section.');

        $this->leap->delete($log);

        return redirect()
            ->route('homeroom-attendance.leap.index', ['section' => $log->section_id])
            ->with('success', 'LeAP entry removed.');
    }
}
