<?php

namespace App\Http\Controllers\HomeroomAttendance;

use App\Http\Controllers\Controller;
use App\Http\Controllers\HomeroomAttendance\Concerns\ResolvesGridContext;
use App\Exports\SubjectAttendanceComplianceExport;
use App\Models\HomeroomAttendance\AttendanceReminder;
use App\Models\HomeroomAttendance\AttendanceSetting;
use App\Models\HomeroomAttendance\ComplianceWaiver;
use App\Services\HomeroomAttendance\ComplianceReportPdfService;
use App\Services\HomeroomAttendance\ComplianceReportService;
use App\Services\HomeroomAttendance\QuarterService;
use App\Services\HomeroomAttendance\RosterService;
use App\Services\HomeroomAttendance\SubjectComplianceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Maatwebsite\Excel\Facades\Excel;

/**
 * Did each subject teacher log Class Record attendance on the days their class
 * met? Per-section matrix for advisers and coordinators; an all-sections
 * overview + teacher ranking and reminders for coordinators/admin.
 */
class ComplianceController extends Controller
{
    use ResolvesGridContext;

    public function __construct(
        private RosterService $roster,
        private SubjectComplianceService $compliance,
        private QuarterService $quarters,
        private ComplianceReportService $reports,
        private ComplianceReportPdfService $reportPdf,
    ) {
    }

    // ── GET /homeroom-attendance/compliance ────────────────────────────────────

    public function index()
    {
        return redirect()->route('homeroom-attendance.monitor');
    }

    // ── GET /homeroom-attendance/monitor ───────────────────────────────────────

    public function monitor(Request $request)
    {
        [$user, $sy, $sections] = $this->shellContext();
        $ranges = $this->quarters->ranges($sy->id);
        $quarters = $ranges->pluck('quarter')->all();

        // Deep link from the Daily page: unknown or unauthorized values fall back to the defaults.
        $wantSection = (int) $request->query('section');
        $wantQuarter = $request->query('quarter');

        return Inertia::render('HomeroomAttendance/Monitor/Index', [
            'schoolYear'  => $sy->only(['id', 'name']),
            'sections'    => $this->shellSections($sections),
            'tabs'        => $this->quarters->tabs($ranges, $ranges->pluck('quarter')->all()),
            'defaultQuarter' => $this->quarters->defaultQuarter($ranges, $quarters),
            'initialSection' => $sections->pluck('id')->contains($wantSection) ? $wantSection : null,
            'initialQuarter' => is_numeric($wantQuarter) && in_array((int) $wantQuarter, $quarters, true) ? (int) $wantQuarter : null,
            'initialTeacher' => $request->query('teacher') !== null ? (int) $request->query('teacher') : null,
            'canOverview' => $user->hasPermission('homeroom-attendance.coordinator-review') || $user->hasPermission('homeroom-attendance.admin'),
            'reminderSettings' => AttendanceSetting::complianceReminders(),
        ]);
    }

    // ── GET /homeroom-attendance/monitor/data ──────────────────────────────────

    public function data(Request $request): JsonResponse
    {
        $data = $request->validate([
            'section' => ['required', 'integer'],
            'quarter' => ['required', 'in:0,1,2,3,4'],
        ]);
        [, $sy, $section] = $this->sectionContext((int) $data['section']);
        $quarter = (int) $data['quarter'];
        $matrix = $this->compliance->matrix($section, $sy, $quarter);

        return response()->json([
            'matrix'    => $matrix,
            'teachers'  => $this->teacherCards($matrix),
            'reminders' => AttendanceReminder::where('section_id', $section->id)
                ->with(['teacher:id,name', 'sender:id,name'])->latest('sent_at')->limit(30)->get()
                ->map(fn ($r) => [
                    'id' => $r->id, 'teacher' => $r->teacher?->name, 'by' => $r->sent_by ? $r->sender?->name : null,
                    'source' => $r->source, 'sent_at' => $r->sent_at->toIso8601String(),
                    'subjects' => collect($r->subjects)->pluck('subject')->all(),
                ]),
        ]);
    }

    /** One card per subject teacher in the section, worst first. */
    private function teacherCards(array $matrix): array
    {
        $cards = [];
        foreach ($matrix['subjects'] as $row) {
            $id = $row['teacher_id'];
            $cards[$id] ??= [
                'teacher_id' => $id, 'name' => $row['teacher_name'], 'expected' => 0, 'logged' => 0,
                'missing' => 0, 'pending' => 0, 'waived' => 0, 'subjects' => [],
                'last_reminded' => $matrix['lastReminded'][$id] ?? null,
            ];
            foreach (['expected', 'logged', 'missing', 'pending', 'waived'] as $k) {
                $cards[$id][$k] += $row[$k];
            }
            $dates = $matrix['teacherMissing'][$id][$row['key']]['dates'] ?? [];
            sort($dates);
            $cards[$id]['subjects'][] = [
                'key' => $row['key'], 'subject_id' => $row['subject_id'] ?? null,
                'name' => $row['subject_name'].(isset($row['shared']) ? ' ('.$row['class_label'].')' : ''),
                'rate' => $row['rate'], 'missing' => $row['missing'], 'dates' => $dates,
            ];
        }

        foreach ($cards as &$c) {
            $judged = $c['logged'] + $c['missing'];
            $c['rate'] = $judged > 0 ? (int) round($c['logged'] / $judged * 100) : null;
        }
        unset($c);

        usort($cards, fn ($a, $b) => $b['missing'] <=> $a['missing'] ?: strcmp($a['name'], $b['name']));

        return $cards;
    }

    // ── GET /homeroom-attendance/monitor/report ────────────────────────────────

    public function report(Request $request)
    {
        $data = $request->validate([
            'section'  => ['required', 'string'],           // an id, or "all"
            'quarter'  => ['required', 'in:0,1,2,3,4'],
            'from'     => ['nullable', 'date', 'required_with:to'],
            'to'       => ['nullable', 'date', 'required_with:from', 'after_or_equal:from'],
            'format'   => ['required', 'in:pdf,xlsx'],
        ]);

        [$user, $sy, $sections] = $this->shellContext();
        $term = $this->roster->currentAcademicTerm($sy);
        if ($data['section'] !== 'all') {
            $sections = collect([$this->roster->authorizedSection($user, (int) $data['section'], $sy, $term)]);
        }

        $range = ! empty($data['from']) ? [$data['from'], $data['to']] : null;
        $report = $this->reports->build($user, $sy, $term, $sections, (int) $data['quarter'], $range);

        if ($data['format'] === 'xlsx') {
            return Excel::download(new SubjectAttendanceComplianceExport($report), 'Subject-Attendance-Compliance.xlsx');
        }

        return $this->reportPdf->render($report);
    }

    // ── POST /homeroom-attendance/monitor/waive ────────────────────────────────

    public function waive(Request $request): JsonResponse
    {
        $data = $request->validate([
            'section_id' => ['required', 'integer'],
            'teacher_id' => ['required', 'integer', 'exists:users,id'],
            'subject_id' => ['nullable', 'integer'],
            'dates'      => ['required', 'array', 'min:1', 'max:31'],
            'dates.*'    => ['required', 'date_format:Y-m-d'],
            'reason'     => ['required', 'string', 'min:5', 'max:500'],
        ]);
        [$user, $sy, $section] = $this->sectionContext((int) $data['section_id']);

        // Separation of duties: nobody excuses their own missing attendance
        // unless they hold a coordinator/admin role.
        abort_if(
            (int) $data['teacher_id'] === $user->id
                && ! $user->hasPermission('homeroom-attendance.coordinator-review')
                && ! $user->hasPermission('homeroom-attendance.admin'),
            403,
            'You cannot excuse your own class attendance. Ask the Homeroom Coordinator.',
        );

        // The teacher (and subject) must really be scheduled in this section.
        $rows = collect($this->compliance->matrix($section, $sy, (int) $this->quarters->bucket($this->quarters->ranges($sy->id), now()->toDateString()))['subjects'])
            ->where('teacher_id', (int) $data['teacher_id']);
        abort_if($rows->isEmpty(), 422, 'That teacher has no scheduled class in this section.');
        abort_if(
            ! empty($data['subject_id']) && ! $rows->contains('subject_id', (int) $data['subject_id']),
            422,
            'That teacher does not teach this subject in this section.',
        );

        foreach (array_unique($data['dates']) as $date) {
            ComplianceWaiver::firstOrCreate(
                ['section_id' => $section->id, 'teacher_id' => $data['teacher_id'], 'subject_id' => $data['subject_id'] ?? null, 'date' => $date],
                ['reason' => $data['reason'], 'created_by' => $user->id],
            );
        }

        return response()->json(['message' => 'Marked as excused.']);
    }

    // ── DELETE /homeroom-attendance/monitor/waive/{waiver} ─────────────────────

    public function unwaive(ComplianceWaiver $waiver): JsonResponse
    {
        $this->sectionContext($waiver->section_id);   // 403 unless the user can see that section
        $waiver->delete();

        return response()->json(['message' => 'Excuse removed.']);
    }

    // ── GET /homeroom-attendance/compliance/overview ───────────────────────────

    public function overview(Request $request): JsonResponse
    {
        $data = $request->validate(['quarter' => ['nullable', 'in:0,1,2,3,4']]);
        [$user, $sy] = $this->shellContext();
        $term = $this->roster->currentAcademicTerm($sy);

        $ranges = $this->quarters->ranges($sy->id);
        $quarter = $this->quarters->requested($data['quarter'] ?? null, $ranges, $ranges->pluck('quarter')->all());

        return response()->json([
            'quarter'     => $quarter,
            'tabs'        => $this->quarters->tabs($ranges, $ranges->pluck('quarter')->all()),
            'hasCalendar' => $ranges->isNotEmpty(),
        ] + $this->compliance->overview($user, $sy, $term, $quarter));
    }

    // ── GET /homeroom-attendance/compliance/matrix ─────────────────────────────

    public function matrix(Request $request): JsonResponse
    {
        $data = $request->validate([
            'section' => ['required', 'integer'],
            'quarter' => ['required', 'in:0,1,2,3,4'],
        ]);
        [, $sy, $section] = $this->sectionContext((int) $data['section']);

        return response()->json($this->compliance->matrix($section, $sy, (int) $data['quarter']));
    }

    // ── POST /homeroom-attendance/compliance/remind ────────────────────────────

    public function remind(Request $request): JsonResponse
    {
        $data = $request->validate([
            'teacher_id' => ['required', 'integer', 'exists:users,id'],
            'section_id' => ['nullable', 'integer'],
            'quarter'    => ['required', 'in:0,1,2,3,4'],
        ]);

        [$user, $sy] = $this->shellContext();
        $term = $this->roster->currentAcademicTerm($sy);
        $section = isset($data['section_id']) ? $this->sectionContext((int) $data['section_id'])[2] : null;

        $result = $this->compliance->remind($user, $sy, $term, (int) $data['teacher_id'], $section, (int) $data['quarter']);

        return response()->json($result + ['message' => 'Reminder sent.']);
    }
}
