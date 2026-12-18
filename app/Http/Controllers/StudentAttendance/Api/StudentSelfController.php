<?php

namespace App\Http\Controllers\StudentAttendance\Api;

use App\Http\Controllers\Controller;
use App\Models\ClassRecord\ClassRecordAssessment;
use App\Services\ClassRecord\StudentWeeklyAssessmentView;
use App\Services\ClassRecord\WatRuleService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use App\Models\FacultyLoading\ClassSchedule;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\Registrar\StudentEnrollment;
use App\Models\StudentAttendance\StudentAttendanceLog;
use App\Models\User;
use App\Services\SchoolCalendarService;
use App\Services\DigitalSignatureService;
use App\Services\SCM\ScmReleasedGradesService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class StudentSelfController extends Controller
{
    public function __construct(private DigitalSignatureService $sigService, private ScmReleasedGradesService $releasedGrades)
    {
    }

    /**
     * Resolve the student_id for the authenticated student.
     * The Sanctum token is issued directly against the Student model, so
     * $request->user() already IS the student — no users/mobile-link lookup.
     */
    private function resolveStudentId(Request $request): ?int
    {
        return $request->user()?->id;
    }

    /**
     * GET /api/mobile/student/profile
     */
    public function profile(Request $request): JsonResponse
    {
        $studentId = $this->resolveStudentId($request);

        if (! $studentId) {
            return response()->json(['message' => 'Student account not fully set up.'], 404);
        }

        $student = DB::table('students')
            ->where('id', $studentId)
            ->first(['id', 'pisaysystemID', 'lastname', 'firstname', 'middlename', 'sex', 'student_email', 'img']);

        if (! $student) {
            return response()->json(['message' => 'Student record not found.'], 404);
        }

        $schoolYear  = SchoolYear::where('is_current', true)->first();
        $enrollment  = $schoolYear
            ? StudentEnrollment::with('section')
                ->where('student_id', $studentId)
                ->where('school_year_id', $schoolYear->id)
                ->where('status', 'enrolled')
                ->first()
            : null;

        return response()->json([
            'student' => [
                'id'          => $student->id,
                'barcode'     => $student->pisaysystemID,
                'name'        => trim("{$student->lastname}, {$student->firstname}"),
                'sex'         => $student->sex,
                'email'       => $student->student_email,
                'has_photo'   => (bool) $student->img,
                'grade_level' => $enrollment?->grade_level,
                'section'     => $enrollment?->section
                    ? $enrollment->section->sectionname
                    : null,
                'school_year' => $schoolYear?->name,
            ],
        ]);
    }

    /**
     * GET /api/mobile/student/photo
     *
     * Self-scoped mirror of StudentController::proxyPhoto — deliberately
     * takes no student-id parameter so it can only ever stream the token's
     * own photo (Sanctum tokens for students are issued directly against
     * the Student model, per resolveStudentId()).
     */
    public function photo(Request $request)
    {
        $studentId = $this->resolveStudentId($request);
        abort_if(! $studentId, 404);

        $img = DB::table('students')->where('id', $studentId)->value('img');
        abort_if(! $img, 404);

        if (str_contains($img, '/')) {
            abort_if(! Storage::disk('s3')->exists($img), 404);
            $content = Storage::disk('s3')->get($img);
            $mime = Storage::disk('s3')->mimeType($img) ?: 'image/jpeg';

            return response($content, 200, [
                'Content-Type'  => $mime,
                'Cache-Control' => 'private, max-age=3600',
            ]);
        }

        $localPath = storage_path("app/public/students_profile_picture/{$img}");
        abort_if(! file_exists($localPath), 404);

        return response()->file($localPath, ['Cache-Control' => 'private, max-age=3600']);
    }

    /**
     * GET /api/mobile/student/id-card
     *
     * Every field the physical CR-80 card prints (see
     * StudentController::idCard, the web/print equivalent this mirrors),
     * self-scoped the same way the rest of this controller is.
     */
    public function idCard(Request $request): JsonResponse
    {
        $studentId = $this->resolveStudentId($request);

        if (! $studentId) {
            return response()->json(['message' => 'Student account not fully set up.'], 404);
        }

        $student = DB::table('students')->where('id', $studentId)->first();

        if (! $student) {
            return response()->json(['message' => 'Student record not found.'], 404);
        }

        $schoolYear = SchoolYear::where('is_current', true)->first();
        $enrollment = $schoolYear
            ? StudentEnrollment::with('section')
                ->where('student_id', $studentId)
                ->where('school_year_id', $schoolYear->id)
                ->where('status', 'enrolled')
                ->first()
            : null;

        $ocdUser = User::whereHas('roles', fn ($q) => $q->where('name', 'OCD'))->first();

        $address = implode(', ', array_filter([
            $student->houseno,
            filled($student->barangay ?? '') ? 'Brgy. ' . $student->barangay : null,
            $student->municipal,
            $student->province,
        ], fn ($v) => filled($v)));

        return response()->json([
            'student' => [
                'name'        => trim("{$student->lastname}, {$student->firstname}"),
                'barcode'     => $student->pisaysystemID ?: null,
                'lrn'         => $student->lrn,
                'has_photo'   => (bool) $student->img,
                'grade_level' => $enrollment?->grade_level,
                'section'     => $enrollment?->section?->sectionname,
                'school_year' => $schoolYear?->name,
            ],
            'ocd' => [
                'name'          => 'MELBA C. PATACSIL, PhD',
                'position'      => 'Campus Director',
                'signature_uri' => $ocdUser ? $this->sigService->getSignatureDataUri($ocdUser) : null,
            ],
            'emergency' => [
                'guardian_name' => $student->contactperson ?: null,
                'contact_no'    => $student->contactno1 ?: null,
                'address'       => $address ?: null,
            ],
        ]);
    }

    /**
     * GET /api/mobile/student/grades
     */
    public function grades(Request $request): JsonResponse
    {
        $studentId = $this->resolveStudentId($request);

        if (! $studentId) {
            return response()->json(['message' => 'Student account not fully set up.'], 404);
        }

        $student = DB::table('students')
            ->where('id', $studentId)
            ->first(['id', 'lastname', 'firstname']);

        return response()->json(
            $this->releasedGrades->payload($studentId, $request->integer('school_year_id') ?: null, $student)
        );
    }

    /**
     * GET /api/mobile/student/schedule
     */
    public function schedule(Request $request): JsonResponse
    {
        $studentId = $this->resolveStudentId($request);

        if (! $studentId) {
            return response()->json(['message' => 'Student account not fully set up.'], 404);
        }

        $schoolYear = SchoolYear::where('is_current', true)->first();

        if (! $schoolYear) {
            return response()->json([
                'student'     => null,
                'school_year' => null,
                'schedule'    => [],
            ]);
        }

        $enrollment = StudentEnrollment::where('student_id', $studentId)
            ->where('school_year_id', $schoolYear->id)
            ->where('status', 'enrolled')
            ->first();

        $student = DB::table('students')
            ->where('id', $studentId)
            ->first(['id', 'lastname', 'firstname']);

        if (! $enrollment) {
            return response()->json([
                'student'     => $student ? [
                    'id'   => $student->id,
                    'name' => trim("{$student->lastname}, {$student->firstname}"),
                ] : null,
                'school_year' => $schoolYear->name,
                'section'     => null,
                'schedule'    => [],
            ]);
        }

        $schedules = ClassSchedule::with(['subject', 'faculty'])
            ->classes()
            ->where('section_id', $enrollment->section_id)
            ->where('school_year_id', $schoolYear->id)
            ->occupying()
            ->orderByRaw("FIELD(day_of_week,'Monday','Tuesday','Wednesday','Thursday','Friday','Saturday','Sunday')")
            ->orderBy('start_time')
            ->get();

        $section = DB::table('sections')
            ->where('id', $enrollment->section_id)
            ->first(['id', 'sectionname', 'levelid']);

        $dayOrder = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];
        $grouped  = array_fill_keys($dayOrder, []);
        $isProvisional = false;

        foreach ($schedules as $s) {
            $day = $s->day_of_week;
            if (! isset($grouped[$day])) {
                $grouped[$day] = [];
            }
            if ($s->status !== 'active') {
                $isProvisional = true;
            }
            $grouped[$day][] = [
                'id'           => $s->id,
                'subject_name' => $s->subject?->name ?? 'Unknown Subject',
                'subject_code' => $s->subject?->code,
                'teacher_name' => $s->faculty?->name,
                'start_time'   => $s->start_time,
                'end_time'     => $s->end_time,
                'duration_min' => $s->duration_minutes,
                'status'       => $s->status,
            ];
        }

        $filtered = array_filter($grouped, fn ($slots) => count($slots) > 0);

        return response()->json([
            'student'        => $student ? [
                'id'   => $student->id,
                'name' => trim("{$student->lastname}, {$student->firstname}"),
            ] : null,
            'school_year'    => $schoolYear->name,
            'section'        => $section ? [
                'name'        => $section->sectionname,
                'grade_level' => $section->levelid,
            ] : null,
            'schedule'       => $filtered,
            'is_provisional' => $isProvisional,
        ]);
    }

    /**
     * GET /api/mobile/student/assessments
     *
     * The student's plotted assessments for the current Mon–Sun week and the
     * 14 days after it, from every class record whose quarter roster they are
     * on — regular, core, science-core and elective alike (matched by roster,
     * never by homeroom section). Read-only: titles, dates and max scores only.
     */
    public function assessments(Request $request): JsonResponse
    {
        $studentId = $this->resolveStudentId($request);

        if (! $studentId) {
            return response()->json(['message' => 'Student account not fully set up.'], 404);
        }

        $weekStart = Carbon::today()->startOfWeek(Carbon::MONDAY);
        $weekEnd = $weekStart->copy()->addDays(6);
        $upcomingEnd = $weekEnd->copy()->addDays(14);
        $schoolYear = SchoolYear::where('is_current', true)->first();

        $rows = collect();
        if ($schoolYear) {
            // One row per occurrence date (multi-date plots), the same query the
            // Weekly Assessment Tracker uses; activity_date alone is only the
            // earliest date.
            $dateSql = WatRuleService::OCCURRENCE_DATE_SQL;
            $rows = WatRuleService::assessmentOccurrencesQuery($schoolYear->id)
                ->join('class_record_students as crs', 'crs.class_record_quarter_id', '=', 'crq.id')
                ->where('crs.student_id', $studentId)
                ->where('crs.is_active', true)
                ->leftJoin('subjects as sub', 'sub.id', '=', 'cr.subject_id')
                ->leftJoin('grading_categories as gc', 'gc.id', '=', 'class_record_assessments.grading_category_id')
                ->whereRaw($dateSql.' BETWEEN ? AND ?', [$weekStart->toDateString(), $upcomingEnd->toDateString()])
                ->orderByRaw($dateSql)
                ->orderBy('class_record_assessments.assessment_number')
                ->orderBy('class_record_assessments.id')
                ->get([
                    'class_record_assessments.*',
                    'cr.subject_name',
                    'sub.subject_type',
                    'gc.name as category_name',
                    DB::raw($dateSql.' as occurrence_date'),
                ]);
        }

        $items = $rows->map(fn ($a) => [
            'id'           => $a->id,
            'title'        => $a->title,
            'subject'      => $a->subject_name,
            'subject_type' => $a->subject_type,
            'date'         => Carbon::parse($a->occurrence_date)->toDateString(),
            'type'         => ClassRecordAssessment::TYPES[$a->assessment_type] ?? $a->category_name,
            'is_graded'    => (bool) $a->is_graded,
            'is_major'     => (bool) $a->is_major,
            'max_score'    => $a->max_score !== null ? (float) $a->max_score : null,
        ]);

        $weekEndDate = $weekEnd->toDateString();

        return response()->json([
            'school_year' => $schoolYear?->name,
            'week'        => ['start' => $weekStart->toDateString(), 'end' => $weekEndDate],
            'this_week'   => $items->filter(fn ($i) => $i['date'] <= $weekEndDate)->values(),
            'upcoming'    => $items->filter(fn ($i) => $i['date'] > $weekEndDate)->values(),
        ]);
    }

    /**
     * GET /api/mobile/student/weekly-assessments?week=YYYY-MM-DD
     *
     * The student's own APPROVED Weekly Assessment schedule for one week (default: this week) — the same
     * data as the approval email, built by the same service. state is approved / pending_update /
     * not_approved; prev/next are the neighbouring reachable weeks. Schedule facts only, never scores.
     */
    public function weeklyAssessments(Request $request, StudentWeeklyAssessmentView $view): JsonResponse
    {
        $studentId = $this->resolveStudentId($request);

        if (! $studentId) {
            return response()->json(['message' => 'Student account not fully set up.'], 404);
        }

        try {
            return response()->json($view->forStudent($studentId, $request->query('week')));
        } catch (ModelNotFoundException) {
            return response()->json(['message' => 'That week is not available.'], 404);
        }
    }

    /**
     * GET /api/mobile/student/attendance
     *
     * Query params: date (YYYY-MM-DD, defaults today), per_page (max 50)
     */
    public function attendance(Request $request): JsonResponse
    {
        $studentId = $this->resolveStudentId($request);

        if (! $studentId) {
            return response()->json(['message' => 'Student account not fully set up.'], 404);
        }

        $date    = $request->input('date', now()->toDateString());
        $perPage = \App\Support\PerPage::resolve(20, 50);

        $paginated = StudentAttendanceLog::where('student_id', $studentId)
            ->whereDate('scan_time', $date)
            ->orderBy('scan_time')
            ->paginate($perPage);

        $student = DB::table('students')
            ->where('id', $studentId)
            ->first(['id', 'lastname', 'firstname']);

        $data = $paginated->map(fn ($log) => [
            'id'            => $log->id,
            'student_id'    => $log->student_id,
            'student_name'  => $student
                ? trim("{$student->lastname}, {$student->firstname}")
                : 'Unknown',
            'type'          => $log->type,
            'type_label'    => $log->type === 'in' ? 'Time In' : 'Time Out',
            'scan_time'     => $log->scan_time->toIso8601String(),
            'gate_location' => $log->gate_location,
            'source'        => $log->source,
        ]);

        return response()->json([
            'date'       => $date,
            'data'       => $data,
            'pagination' => [
                'current_page' => $paginated->currentPage(),
                'last_page'    => $paginated->lastPage(),
                'per_page'     => $paginated->perPage(),
                'total'        => $paginated->total(),
                'has_more'     => $paginated->hasMorePages(),
            ],
        ]);
    }

    /**
     * GET /api/mobile/student/attendance/summary
     */
    public function attendanceSummary(Request $request, SchoolCalendarService $calendar): JsonResponse
    {
        $studentId = $this->resolveStudentId($request);

        if (! $studentId) {
            return response()->json(['message' => 'Student account not fully set up.'], 404);
        }

        $gradeLevel = $this->currentGradeLevel($studentId);
        $today = Carbon::now()->startOfDay();
        $monthStart = $today->copy()->startOfMonth();

        [$monthPresent, $monthSchoolDays] = $this->presentAndSchoolDays(
            $studentId, $monthStart, $today, $gradeLevel, $calendar,
        );

        $weekly = [];
        for ($i = 8; $i >= 0; $i--) {
            $weekStart = $today->copy()->subWeeks($i)->startOfWeek(Carbon::MONDAY);
            $weekEnd = $weekStart->copy()->endOfWeek(Carbon::SUNDAY);
            if ($weekEnd->greaterThan($today)) {
                $weekEnd = $today->copy();
            }

            [$present, $schoolDays] = $this->presentAndSchoolDays(
                $studentId, $weekStart, $weekEnd, $gradeLevel, $calendar,
            );

            $weekly[] = [
                'week_start' => $weekStart->toDateString(),
                'present' => $present,
                'school_days' => $schoolDays,
                'rate' => $schoolDays > 0 ? round($present / $schoolDays, 4) : null,
            ];
        }

        return response()->json([
            'month_present' => $monthPresent,
            'month_school_days' => $monthSchoolDays,
            'month_rate' => $monthSchoolDays > 0 ? round($monthPresent / $monthSchoolDays, 4) : null,
            'weekly' => $weekly,
        ]);
    }

    private function currentGradeLevel(int $studentId): ?int
    {
        $schoolYear = SchoolYear::where('is_current', true)->first();
        if (! $schoolYear) {
            return null;
        }

        $enrollment = StudentEnrollment::where('student_id', $studentId)
            ->where('school_year_id', $schoolYear->id)
            ->where('status', 'enrolled')
            ->first();

        return $enrollment?->grade_level;
    }

    /**
     * @return array{0: int, 1: int} [present days, school days] in the
     *   inclusive [$start, $end] range.
     */
    private function presentAndSchoolDays(
        int $studentId,
        Carbon $start,
        Carbon $end,
        ?int $gradeLevel,
        SchoolCalendarService $calendar,
    ): array {
        $present = StudentAttendanceLog::where('student_id', $studentId)
            ->where('type', 'in')
            ->whereBetween('scan_time', [$start, $end->copy()->endOfDay()])
            ->get()
            ->map(fn ($log) => $log->scan_time->toDateString())
            ->unique()
            ->count();

        $schoolDays = 0;
        for ($date = $start->copy(); $date->lessThanOrEqualTo($end); $date->addDay()) {
            if ($calendar->isSchoolDay($date->toDateString(), $gradeLevel)) {
                $schoolDays++;
            }
        }

        return [$present, $schoolDays];
    }
}
