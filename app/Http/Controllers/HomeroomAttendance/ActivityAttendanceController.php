<?php

namespace App\Http\Controllers\HomeroomAttendance;

use App\Http\Controllers\Controller;
use App\Models\FacultyLoading\Section;
use App\Models\HomeroomAttendance\ActivityLog;
use App\Models\AMS\Activity as AmsActivity;
use App\Services\HomeroomAttendance\ActivityAttendanceService;
use App\Services\HomeroomAttendance\ActivitySourceService;
use App\Services\HomeroomAttendance\RosterService;
use App\Http\Controllers\HomeroomAttendance\Concerns\ResolvesGridContext;
use App\Services\HomeroomAttendance\QuarterAttendancePdfService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;

class ActivityAttendanceController extends Controller
{
    use ResolvesGridContext;

    public function __construct(
        private RosterService $roster,
        private ActivityAttendanceService $activity,
        private ActivitySourceService $sources,
        private QuarterAttendancePdfService $pdf,
    ) {
    }

    // ── GET /homeroom-attendance/activities ────────────────────────────────────

    public function index(Request $request)
    {
        [, $sy, $sections] = $this->shellContext();

        return Inertia::render('HomeroomAttendance/Activities/Index', [
            'sections'   => $this->shellSections($sections),
            'sectionId'  => $this->sectionFromQuery($request, $sections),
            'schoolYear' => $sy->only(['id', 'name']),
        ]);
    }

    // ── GET /homeroom-attendance/activities/grid ───────────────────────────────

    public function gridData(Request $request): JsonResponse
    {
        $data = $request->validate([
            'section' => ['required', 'integer'],
            'quarter' => ['nullable', 'in:0,1,2,3,4'],
        ]);
        [, $sy, $section] = $this->sectionContext((int) $data['section']);

        return response()->json($this->activity->grid($section, $sy, $data['quarter'] ?? null));
    }

    // ── GET /homeroom-attendance/activities/print ──────────────────────────────

    public function print(Request $request): StreamedResponse
    {
        $data = $request->validate([
            'section' => ['required', 'integer'],
            'quarter' => ['required', 'in:0,1,2,3,4'],
        ]);
        [$user, $sy, $section] = $this->sectionContext((int) $data['section']);

        $grid = $this->activity->grid($section, $sy, $data['quarter']);

        $headers = [];
        foreach ($grid['activities'] as $a) {
            $when = Carbon::parse($a['date'])->format('M j');
            $title = Str::limit($a['title'], 16);
            $headers[] = ['label' => $title, 'sub' => $when.' AM'];
            $headers[] = ['label' => $title, 'sub' => $when.' PM'];
        }

        $code = ['present' => 'P', 'absent' => 'A'];
        $rows = array_map(function ($student) use ($grid, $code) {
            $cells = [];
            foreach ($grid['activities'] as $a) {
                $cell = $student['cells'][$a['id']] ?? null;
                $cells[] = $cell && $cell['am'] ? $code[$cell['am']] : '–';
                $cells[] = $cell && $cell['pm'] ? $code[$cell['pm']] : '–';
            }

            return [
                'name'   => $student['name'],
                'sex'    => $student['sex'],
                'cells'  => $cells,
                'totals' => [$student['totals']['attended'], $student['totals']['missed']],
            ];
        }, $grid['students']);

        return $this->pdf->render(
            'Attendance During Activities',
            $section, $sy, $grid['quarter'], $headers, $rows,
            ['Attended', 'Missed'],
            $this->advisoryUserFor($user, $sy, $section),
            'Activity-Attendance',
            'P = Present, A = Absent, – = not logged. Each activity is split into AM and PM sessions; a half-day activity shows – for the session not held.',
        );
    }

    // ── GET /homeroom-attendance/activities/create ─────────────────────────────

    public function create(Request $request)
    {
        $user = Auth::user();
        $sy = $this->roster->currentSchoolYear();
        $term = $this->roster->currentAcademicTerm($sy);

        $sections = $this->roster->accessibleSections($user, $term->id, $sy->id);
        abort_if($sections->isEmpty(), 403, 'You have no homeroom advisory sections assigned.');

        $sectionId = (int) $request->query('section', $sections->first()->id);
        abort_unless($sections->pluck('id')->contains($sectionId), 403, 'You do not have access to that section.');

        $students = $this->roster->studentsForSection($sectionId, $sy->id);

        return Inertia::render('HomeroomAttendance/Activities/Create', [
            'sections'  => $sections->map(fn (Section $s) => ['id' => $s->id, 'name' => $s->sectionname, 'level' => $s->levelid]),
            'sectionId' => $sectionId,
            'students'  => $students->map(fn ($s) => [
                'student_id' => $s->id,
                'name'       => trim("{$s->lastname}, {$s->firstname} {$s->middlename}"),
                'sex'        => $s->sex,
            ])->values(),
        ]);
    }

    // ── GET /homeroom-attendance/activities/sources ────────────────────────────

    /** AMS activities and published day adjustments the adviser can start this day's log from. */
    public function sources(Request $request): JsonResponse
    {
        $data = $request->validate([
            'section' => ['required', 'integer'],
            'date'    => ['required', 'date'],
        ]);
        [, $sy, $section] = $this->sectionContext((int) $data['section']);

        return response()->json($this->sources->options($section, $sy->id, Carbon::parse($data['date'])->toDateString()));
    }

    // ── GET /homeroom-attendance/activities/prefill ────────────────────────────

    public function prefill(Request $request): JsonResponse
    {
        $data = $request->validate([
            'section'         => ['required', 'integer'],
            'date'            => ['required', 'date'],
            'ams_activity_id' => ['required', 'integer', 'exists:ams_activities,id'],
        ]);
        [, $sy, $section] = $this->sectionContext((int) $data['section']);

        return response()->json($this->sources->prefillFromAms(
            $section, $sy->id, AmsActivity::findOrFail($data['ams_activity_id']), Carbon::parse($data['date'])->toDateString(),
        ));
    }

    // ── POST /homeroom-attendance/activities ───────────────────────────────────

    public function store(Request $request)
    {
        $user = Auth::user();
        $sy = $this->roster->currentSchoolYear();
        $term = $this->roster->currentAcademicTerm($sy);

        $data = $request->validate([
            'section_id'              => ['required', 'integer'],
            'title'                    => ['required', 'string', 'max:255'],
            'activity_date'            => ['required', 'date'],
            'is_off_campus'            => ['sometimes', 'boolean'],
            'session'                  => ['sometimes', 'in:whole,am,pm'],
            'ams_activity_id'          => ['nullable', 'integer', 'exists:ams_activities,id'],
            'rows'                      => ['required', 'array', 'min:1'],
            'rows.*.student_id'        => ['required', 'integer'],
            'rows.*.included'          => ['sometimes', 'boolean'],
            'rows.*.am_status'         => ['required', 'in:present,absent'],
            'rows.*.pm_status'         => ['required', 'in:present,absent'],
            'rows.*.remarks'           => ['nullable', 'string', 'max:255'],
        ]);

        abort_unless(
            $this->roster->canAccessSection($user, (int) $data['section_id'], $term->id),
            403,
            'You do not have access to that section.',
        );

        // A student unticked on the form (e.g. not on the AMS Special Order) was in class: no record for them.
        $rows = array_values(array_filter($data['rows'], fn ($r) => $r['included'] ?? true));
        abort_if($rows === [], 422, 'Mark at least one student for this activity.');

        $this->activity->record(
            (int) $data['section_id'],
            $sy->id,
            $data['title'],
            $data['activity_date'],
            $data['is_off_campus'] ?? false,
            $user->id,
            $this->rosterRows($rows, (int) $data['section_id'], $sy->id),
            $data['session'] ?? 'whole',
            $data['ams_activity_id'] ?? null,
        );

        return redirect()
            ->route('homeroom-attendance.activities.index', ['section' => $data['section_id']])
            ->with('success', 'Activity attendance recorded.');
    }

    // ── GET /homeroom-attendance/activities/{log}/edit ─────────────────────────

    public function edit(ActivityLog $log)
    {
        [, $sy] = $this->editableLog($log);

        $records = $log->records()->get()->keyBy('student_id');
        $students = $this->roster->studentsForSection($log->section_id, $sy->id);

        return Inertia::render('HomeroomAttendance/Activities/Edit', [
            'log' => [
                'id'            => $log->id,
                'section_id'    => $log->section_id,
                'title'         => $log->title,
                'activity_date' => $log->activity_date->toDateString(),
                'is_off_campus' => $log->is_off_campus,
                'session'       => $log->session,
            ],
            'students' => $students->map(function ($s) use ($records) {
                $r = $records->get($s->id);

                return [
                    'student_id' => $s->id,
                    'name'       => trim("{$s->lastname}, {$s->firstname} {$s->middlename}"),
                    'sex'        => $s->sex,
                    'included'   => $r !== null,
                    'am_status'  => $r->am_status ?? 'present',
                    'pm_status'  => $r->pm_status ?? 'present',
                    'remarks'    => $r->remarks ?? '',
                ];
            })->values(),
        ]);
    }

    // ── PUT /homeroom-attendance/activities/{log} ──────────────────────────────

    public function update(Request $request, ActivityLog $log)
    {
        [$user, $sy] = $this->editableLog($log);

        $data = $request->validate([
            'title'               => ['required', 'string', 'max:255'],
            'activity_date'       => ['required', 'date'],
            'is_off_campus'       => ['sometimes', 'boolean'],
            'session'             => ['required', 'in:whole,am,pm'],
            'rows'                => ['required', 'array', 'min:1'],
            'rows.*.student_id'   => ['required', 'integer'],
            'rows.*.included'     => ['sometimes', 'boolean'],
            'rows.*.am_status'    => ['required', 'in:present,absent'],
            'rows.*.pm_status'    => ['required', 'in:present,absent'],
            'rows.*.remarks'      => ['nullable', 'string', 'max:255'],
        ]);

        // The new date must stay inside the current school year.
        abort_unless($this->inSchoolYear($data['activity_date'], $sy), 422, 'The activity date must fall within the current school year.');

        $rows = $this->rosterRows($data['rows'], $log->section_id, $sy->id);
        abort_if(collect($rows)->where('included', true)->isEmpty(), 422, 'Mark at least one student for this activity.');

        $this->activity->update(
            $log, $sy->id, $data['title'], $data['activity_date'],
            $data['is_off_campus'] ?? false, $data['session'], $user->id, $rows,
        );

        return redirect()
            ->route('homeroom-attendance.activities.index', ['section' => $log->section_id])
            ->with('success', 'Activity attendance updated.');
    }

    // ── DELETE /homeroom-attendance/activities/{log} ───────────────────────────

    public function destroy(ActivityLog $log)
    {
        $this->editableLog($log);
        $this->activity->delete($log);

        return redirect()
            ->route('homeroom-attendance.activities.index', ['section' => $log->section_id])
            ->with('success', 'Activity deleted.');
    }

    /**
     * The adviser may only touch activities of a section they can access, and
     * only in the current school year (past years are read-only).
     *
     * @return array{\App\Models\User, \App\Models\FacultyLoading\SchoolYear}
     */
    private function editableLog(ActivityLog $log): array
    {
        $user = Auth::user();
        $sy = $this->roster->currentSchoolYear();
        $term = $this->roster->currentAcademicTerm($sy);

        abort_unless($this->roster->canAccessSection($user, $log->section_id, $term->id), 403, 'You do not have access to that section.');
        abort_if($log->is_leap, 403, 'LeAP Advising attendance is changed by the LeAP adviser on the LeAP Attendance page.');
        abort_unless($this->inSchoolYear($log->activity_date->toDateString(), $sy), 403, 'Activities from a past school year can no longer be changed.');

        return [$user, $sy];
    }

    private function inSchoolYear(string $date, $sy): bool
    {
        $d = Carbon::parse($date);

        return $d->betweenIncluded(Carbon::parse($sy->start_date ?? '2000-01-01'), Carbon::parse($sy->end_date ?? '2100-01-01'));
    }

    /** Reject student ids that are not on the section's roster. */
    private function rosterRows(array $rows, int $sectionId, int $schoolYearId): array
    {
        $ids = $this->roster->studentsForSection($sectionId, $schoolYearId)->pluck('id')->all();
        foreach ($rows as $row) {
            abort_unless(in_array((int) $row['student_id'], $ids, true), 422, 'A student in the list is not on this section\'s roster.');
        }

        return array_map(fn ($r) => $r + ['included' => true], $rows);
    }
}
