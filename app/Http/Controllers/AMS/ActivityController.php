<?php

namespace App\Http\Controllers\AMS;

use App\Support\StudentOrder;
use App\Http\Controllers\Controller;
use App\Jobs\AMS\SendActivityEvaluationLinks;
use App\Mail\AMS\ActivityInvitationMail;
use App\Models\AMS\Activity;
use App\Models\AMS\ActivityAttendanceDay;
use App\Models\AMS\ActivityCoProponent;
use App\Models\AMS\ActivityParticipant;
use App\Models\AMS\ActivitySpeakerEvaluation;
use App\Models\AMS\ActivityStudentAttendance;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\FacultyLoading\Section;
use App\Models\Registrar\StudentEnrollment;
use App\Models\Student;
use App\Models\User;
use App\Exports\AMS\ActivityEvaluationExport;
use App\Services\AMS\ActivityEvaluationExportService;
use App\Services\AMS\ActivityEvaluationEligibilityService;
use App\Services\AMS\ActivityEvaluationSummaryService;
use App\Services\AMS\ActivityFileService;
use App\Services\AMS\CertificateService;
use App\Services\GoogleCalendarService;
use App\Support\EvaluationLink;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Maatwebsite\Excel\Facades\Excel;

class ActivityController extends Controller
{
    private const FILE_FIELDS = ['banner', 'special_order', 'activity_report', 'official_documentation'];

    /** base64 characters for a 10 MB file (×4/3). */
    private const MAX_ATTACHMENT_CHARS = 14000000;

    public function __construct(
        private CertificateService $certService,
        private ActivityFileService $fileService,
        private ActivityEvaluationSummaryService $evalSummaryService,
        private ActivityEvaluationExportService $evalExportService,
        private ActivityEvaluationEligibilityService $evaluationEligibility,
        private GoogleCalendarService $calendarService,
    ) {}

    // ── CRUD ─────────────────────────────────────────────────────────────────

    public function index()
    {
        $user  = Auth::user();
        $query = Activity::with('creator')->orderByDesc('start_date');

        if (!$user->isSuperAdmin() && !$user->hasAnyPermission(['activities.view_all', 'activities.monitor', 'activities.evaluation_committee'])) {
            $coProponentIds = ActivityCoProponent::where('employee_id', $user->id)->pluck('activity_id');
            $query->where(function ($q) use ($user, $coProponentIds) {
                $q->where('user_id', $user->id)->orWhereIn('id', $coProponentIds);
            });
        }

        return Inertia::render('AMS/Index', [
            'activities' => $query->get()->map(fn($a) => $this->mapActivity($a)),
        ]);
    }

    public function create()
    {
        $this->requireManage();
        return Inertia::render('AMS/Form', [
            'activity'  => null,
            'employees' => $this->employeeList(),
        ]);
    }

    public function store(Request $request)
    {
        $this->requireManage();
        $data      = $this->validated($request);
        $mealPlans = $data['meal_plans'] ?? [];
        $speakers  = $data['speakers'] ?? [];
        unset($data['meal_plans'], $data['speakers']);
        foreach (self::FILE_FIELDS as $field) {
            unset($data[$field]);
        }
        $data['user_id'] = Auth::id();

        $activity = Activity::create($data);

        try {
            $uploads = $this->handleUploads($request, $activity);
        } catch (\Illuminate\Validation\ValidationException $e) {
            $activity->delete();
            throw $e;
        }
        if ($uploads) {
            $activity->update($uploads);
        }

        $this->syncMealPlans($activity, $mealPlans);
        $this->syncSpeakers($activity, $speakers);

        return redirect()->route('ams.activities.index')->with('success', 'Activity created.');
    }

    public function show(Activity $activity)
    {
        $this->authorizeView($activity);
        $activity->load(['creator', 'coProponents.employee', 'participants', 'studentAttendance', 'mealPlans', 'speakers', 'statusChangedBy', 'lifecycleStatusChangedBy']);

        $sectionIds  = $activity->participants->where('participant_type', 'section')->pluck('participant_id');
        $employeeIds = $activity->participants->where('participant_type', 'employee')->pluck('participant_id');
        $studentIds  = $activity->participants->where('participant_type', 'student')->pluck('participant_id');

        $sectionsMap  = Section::whereIn('id', $sectionIds)->get(['id', 'sectionname', 'levelid'])->keyBy('id');
        $employeesMap = User::whereIn('id', $employeeIds)->get(['id', 'name'])->keyBy('id');
        $studentsMap  = Student::whereIn('id', $studentIds)->get(['id', 'firstname', 'lastname', 'middlename'])->keyBy('id');
        $studentAttendanceMap = $activity->studentAttendance->keyBy('participant_id');

        // Evaluation lookup: keyed by "type:participant_id"
        $evaluations = $this->evaluationEligibility->evaluatedMap($activity);

        $attendanceDays = $activity->isMultiDay()
            ? ActivityAttendanceDay::where('activity_id', $activity->id)->get()
                ->groupBy(fn ($row) => $row->participant_type . ':' . $row->participant_id)
            : collect();

        [$canEdit, $canManage] = $this->abilities($activity);

        $participants = $activity->participants->map(function ($p) use ($sectionsMap, $employeesMap, $studentsMap, $studentAttendanceMap, $evaluations, $activity, $attendanceDays, $canManage) {
            if ($p->participant_type === 'section') {
                $s = $sectionsMap[$p->participant_id] ?? null;
                return [
                    'id'             => $p->id,
                    'participant_id' => $p->participant_id,
                    'type'           => 'section',
                    'label'          => $s ? "Grade {$s->levelid} — {$s->sectionname}" : "Section #{$p->participant_id}",
                    'attended'       => $p->attended,
                    'hours_attended' => $p->hours_attended,
                    'evaluated'      => isset($evaluations['section:' . $p->participant_id]),
                ];
            }
            if ($p->participant_type === 'student') {
                $s = $studentsMap[$p->participant_id] ?? null;
                $attendance = $studentAttendanceMap[$p->participant_id] ?? null;
                return [
                    'id'             => $p->id,
                    'participant_id' => $p->participant_id,
                    'type'           => 'student',
                    'label'          => $s?->full_name ?? "Student #{$p->participant_id}",
                    'attended'       => $attendance?->attended ?? 'no',
                    'hours_attended' => $attendance?->hours_attended ?? '0.00',
                    'attendance_id'  => $attendance?->id,
                    'evaluated'      => isset($evaluations['student:' . $p->participant_id]),
                    'has_certificate' => (bool) $attendance?->certificate_path,
                    'daily'          => $attendanceDays->get('student:' . $p->participant_id, collect())
                        ->mapWithKeys(fn ($row) => [$row->date => ['attended' => $row->attended, 'hours' => (float) $row->hours_attended]]),
                ];
            }
            $u = $employeesMap[$p->participant_id] ?? null;
            return [
                'id'             => $p->id,
                'participant_id' => $p->participant_id,
                'type'           => 'employee',
                'label'          => $u?->name ?? "Employee #{$p->participant_id}",
                'attended'       => $p->attended,
                'hours_attended' => $p->hours_attended,
                'evaluated'      => isset($evaluations['employee:' . $p->participant_id]),
                'has_certificate' => (bool) $p->certificate_path,
                // Whoever holds the link answers as this person: only for those who run the activity and hand it out.
                'evaluate_url'   => $canManage ? EvaluationLink::url($activity->id, 'employee', $p->participant_id) : null,
                'daily'          => $attendanceDays->get('employee:' . $p->participant_id, collect())
                    ->mapWithKeys(fn ($row) => [$row->date => ['attended' => $row->attended, 'hours' => (float) $row->hours_attended]]),
            ];
        })->values()->all();

        return Inertia::render('AMS/Show', [
            'activity'     => $this->mapActivity($activity),
            'participants' => $participants,
            'employees'    => $this->employeeList(),
            'sections'     => $this->sectionList(),
            'students'     => $this->studentList(),
            'canEdit'      => $canEdit,
            'canManage'    => $canManage,
            'canToggleEvaluationPeriod' => $this->canToggleEvaluationPeriod($activity),
            'evaluations'  => $this->buildEvaluationSummary($activity),
            'walkinEvalQr' => $this->buildWalkinEvalQr($activity),
            'quizzes'      => \App\Models\Quiz\Quiz::where('source_type', 'activity')
                ->where('source_id', $activity->id)
                ->withCount('questions')
                ->get()
                ->map(fn ($q) => ['id' => $q->id, 'title' => $q->title, 'status' => $q->status, 'question_count' => $q->questions_count]),
        ]);
    }

    public function exportEvaluations(Activity $activity)
    {
        $this->authorizeView($activity);

        $data     = $this->evalExportService->perActivityData($activity);
        $filename = Str::slug($activity->title) . '-evaluations-' . now()->format('Y-m-d') . '.xlsx';

        return Excel::download(new ActivityEvaluationExport($activity, $data), $filename);
    }

    public function edit(Activity $activity)
    {
        $this->authorizeEdit($activity);
        $activity->load(['mealPlans', 'speakers']);
        return Inertia::render('AMS/Form', [
            'activity'  => $this->mapActivity($activity),
            'employees' => $this->employeeList(),
        ]);
    }

    public function update(Request $request, Activity $activity)
    {
        $this->authorizeEdit($activity);
        $data      = $this->validated($request);
        $mealPlans = $data['meal_plans'] ?? [];
        $speakers  = $data['speakers'] ?? [];
        unset($data['meal_plans'], $data['speakers']);
        foreach (self::FILE_FIELDS as $field) {
            unset($data[$field]);
        }

        // Removing the speakers cascades their evaluations — refuse to do that silently.
        if (empty($speakers) && ActivitySpeakerEvaluation::where('activity_id', $activity->id)->exists()) {
            throw ValidationException::withMessages([
                'has_speakers' => 'Speaker evaluations have already been submitted for this activity, so its speakers cannot be removed.',
            ]);
        }

        $uploads = $this->handleUploads($request, $activity, $activity);
        DB::transaction(function () use ($activity, $data, $uploads, $mealPlans, $speakers) {
            $activity->update(array_merge($data, $uploads));
            $this->syncMealPlans($activity, $mealPlans);
            $this->syncSpeakers($activity, $speakers);
        });

        return redirect()->route('ams.activities.show', $activity)->with('success', 'Activity updated.');
    }

    public function destroy(Activity $activity)
    {
        $this->authorizeEdit($activity);
        foreach (self::FILE_FIELDS as $f) {
            $this->fileService->delete($activity->$f);
        }
        $activity->delete();

        return redirect()->route('ams.activities.index')->with('success', 'Activity deleted.');
    }

    // ── Lifecycle (postponed → move; not pursued → cancel) ──────────────────────

    public function move(Request $request, Activity $activity)
    {
        $this->authorizeEdit($activity);
        abort_if($activity->isCancelled(), 403, 'A cancelled activity cannot be moved.');

        $data = $request->validate([
            'start_date' => 'required|date',
            'start_time' => 'required',
            'end_date'   => 'required|date|after_or_equal:start_date',
            'end_time'   => 'required',
            'venue'      => 'required|string|max:255',
            'reason'     => 'nullable|string|max:1000',
        ]);

        $activity->update([
            'start_date'         => $data['start_date'],
            'start_time'         => $data['start_time'],
            'end_date'           => $data['end_date'],
            'end_time'           => $data['end_time'],
            'venue'              => $data['venue'],
            'status_reason'      => $data['reason'] ?? null,
            'status_changed_at'  => now(),
            'status_changed_by'  => Auth::id(),
        ]);

        try {
            $this->calendarService->syncSchedule($activity);
        } catch (\Throwable $e) {
            \Log::warning("AMS calendar resync failed for activity {$activity->id}: " . $e->getMessage());
            report($e);
        }

        return back()->with('success', 'Activity moved.');
    }

    public function cancel(Request $request, Activity $activity)
    {
        $this->authorizeEdit($activity);

        if ($activity->isCancelled()) {
            throw ValidationException::withMessages([
                'status' => 'This activity is already cancelled.',
            ]);
        }

        $data = $request->validate([
            'reason' => 'nullable|string|max:1000',
        ]);

        $activity->update([
            'status'             => Activity::STATUS_CANCELLED,
            'status_reason'      => $data['reason'] ?? null,
            'status_changed_at'  => now(),
            'status_changed_by'  => Auth::id(),
        ]);

        try {
            $this->calendarService->cancelEvent($activity);
        } catch (\Throwable $e) {
            \Log::warning("AMS calendar cancellation failed for activity {$activity->id}: " . $e->getMessage());
            report($e);
        }

        return back()->with('success', 'Activity cancelled.');
    }

    // ── Co-Proponents ─────────────────────────────────────────────────────────

    public function addCoProponent(Request $request, Activity $activity)
    {
        $this->authorizeManage($activity);
        $data = $request->validate(['employee_id' => 'required|exists:users,id']);
        $activity->coProponents()->firstOrCreate(['employee_id' => $data['employee_id']]);

        return back()->with('success', 'Co-proponent added.');
    }

    public function removeCoProponent(Activity $activity, ActivityCoProponent $coProponent)
    {
        $this->authorizeManage($activity);
        $coProponent->delete();

        return back()->with('success', 'Co-proponent removed.');
    }

    // ── Participants (bulk add + invite emails) ───────────────────────────────

    public function addParticipants(Request $request, Activity $activity)
    {
        $this->authorizeManage($activity);

        $data = $request->validate([
            'employee_ids'   => 'nullable|array',
            'employee_ids.*' => 'integer|exists:users,id',
            'section_ids'    => 'nullable|array',
            'section_ids.*'  => 'integer',
            'student_ids'    => 'nullable|array',
            'student_ids.*'  => 'integer|exists:students,id',
        ]);

        $added = 0;
        $calendarEmails = [];

        // Add employee participants
        foreach ($data['employee_ids'] ?? [] as $userId) {
            $participant = ActivityParticipant::firstOrCreate([
                'activity_id'      => $activity->id,
                'participant_id'   => $userId,
                'participant_type' => 'employee',
            ]);

            if ($participant->wasRecentlyCreated) {
                $added++;
                $user = User::find($userId);
                if ($user?->email) {
                    $calendarEmails[] = $user->email;
                    try {
                        Mail::to($user->email)->send(
                            new ActivityInvitationMail($activity, $user->name)
                        );
                    } catch (\Throwable $e) {
                        \Log::warning("AMS invite email failed for {$user->email}: " . $e->getMessage());
                        report($e);
                    }
                }
            }
        }

        // Add section participants + seed student attendance rows
        foreach ($data['section_ids'] ?? [] as $sectionId) {
            $participant = ActivityParticipant::firstOrCreate([
                'activity_id'      => $activity->id,
                'participant_id'   => $sectionId,
                'participant_type' => 'section',
            ]);

            if ($participant->wasRecentlyCreated) {
                $added++;
                $sectionStudents = Student::whereIn('id', DB::table('section_students')
                    ->where('sectionid', $sectionId)
                    ->pluck('studentid'))
                    ->get(['id', 'student_email']);

                foreach ($sectionStudents as $student) {
                    ActivityStudentAttendance::firstOrCreate([
                        'activity_id'    => $activity->id,
                        'participant_id' => $student->id,
                    ]);
                    if ($student->student_email) {
                        $calendarEmails[] = $student->student_email;
                    }
                }
            }
        }

        // Add individually-searched student participants
        foreach ($data['student_ids'] ?? [] as $studentId) {
            $participant = ActivityParticipant::firstOrCreate([
                'activity_id'      => $activity->id,
                'participant_id'   => $studentId,
                'participant_type' => 'student',
            ]);

            if ($participant->wasRecentlyCreated) {
                $added++;
                ActivityStudentAttendance::firstOrCreate([
                    'activity_id'    => $activity->id,
                    'participant_id' => $studentId,
                ]);
                $student = Student::find($studentId);
                if ($student?->student_email) {
                    $calendarEmails[] = $student->student_email;
                }
            }
        }

        if ($calendarEmails) {
            try {
                $this->calendarService->addAttendees($activity, $calendarEmails);
            } catch (\Throwable $e) {
                \Log::warning("AMS calendar invite failed for activity {$activity->id}: " . $e->getMessage());
                report($e);
            }
        }

        $msg = $added > 0
            ? "{$added} participant(s) added. Invitation emails sent."
            : 'All selected participants were already enrolled.';

        return back()->with('success', $msg);
    }

    /**
     * Queue bulk-sending of evaluation invite emails to all present employee
     * participants. The heavy work (per-participant SMTP send) runs in the
     * background; the requester is notified via bell/push when it completes.
     */
    public function sendEvaluationLinks(Activity $activity)
    {
        $this->authorizeManage($activity);

        SendActivityEvaluationLinks::dispatch($activity->id, Auth::id());

        return back()->with('success', 'Sending evaluation links has started. You will be notified once it finishes.');
    }

    /** Open/close the evaluation period. Closing blocks new evaluations (and therefore new certificates for anyone who hasn't evaluated yet) without affecting anyone already evaluated/certified. */
    public function toggleEvaluationPeriod(Request $request, Activity $activity)
    {
        $this->authorizeEvaluationPeriod($activity);
        $data = $request->validate(['open' => 'required|boolean']);

        $activity->update([
            'evaluation_open'               => $data['open'],
            'evaluation_status_changed_at'  => now(),
            'evaluation_status_changed_by'  => Auth::id(),
        ]);

        $message = $data['open']
            ? 'Evaluation period reopened. Participants can submit evaluations again.'
            : 'Evaluation period closed. Anyone who has not yet evaluated can no longer evaluate or receive a certificate.';

        return back()->with('success', $message);
    }

    public function removeParticipant(Activity $activity, ActivityParticipant $participant)
    {
        $this->authorizeManage($activity);

        $calendarEmails = [];

        if ($participant->participant_type === 'section') {
            $sectionStudents = Student::whereIn('id', DB::table('section_students')
                ->where('sectionid', $participant->participant_id)
                ->pluck('studentid'))
                ->get(['id', 'student_email']);

            ActivityStudentAttendance::where('activity_id', $activity->id)
                ->whereIn('participant_id', $sectionStudents->pluck('id'))
                ->delete();

            $calendarEmails = $sectionStudents->pluck('student_email')->filter()->all();
        } elseif ($participant->participant_type === 'student') {
            ActivityStudentAttendance::where('activity_id', $activity->id)
                ->where('participant_id', $participant->participant_id)
                ->delete();

            $email = Student::find($participant->participant_id)?->student_email;
            if ($email) {
                $calendarEmails = [$email];
            }
        } elseif ($participant->participant_type === 'employee') {
            $email = User::find($participant->participant_id)?->email;
            if ($email) {
                $calendarEmails = [$email];
            }
        }

        $participant->delete();

        if ($calendarEmails) {
            try {
                $this->calendarService->removeAttendees($activity, $calendarEmails);
            } catch (\Throwable $e) {
                \Log::warning("AMS calendar removal failed for activity {$activity->id}: " . $e->getMessage());
                report($e);
            }
        }

        return back()->with('success', 'Participant removed.');
    }

    /** Save attendance + hours for a single employee participant. */
    public function saveEmployeeAttendance(Request $request, Activity $activity, ActivityParticipant $participant)
    {
        $this->authorizeManage($activity);
        abort_unless(
            $participant->activity_id === $activity->id && $participant->participant_type === 'employee',
            404
        );

        $data = $request->validate([
            'attended'                       => 'required|in:yes,no',
            'hours_attended'                 => 'nullable|numeric|min:0|max:99.99',
            'daily'                          => 'nullable|array',
            'daily.*.date'                   => 'required_with:daily|date',
            'daily.*.attended'               => 'required_with:daily|in:yes,no',
            'daily.*.hours_attended'         => 'nullable|numeric|min:0|max:99.99',
        ]);

        if ($activity->isMultiDay() && ! empty($data['daily'])) {
            $data = array_merge(
                $data,
                $this->applyDailyAttendance($activity, 'employee', $participant->participant_id, $data['daily'])
            );
        }
        unset($data['daily']);

        if ($participant->certificate_path && (
            ! $this->evaluationEligibility->hasEvaluated($activity, 'employee', $participant->participant_id)
            || $this->shouldInvalidateCertificate($participant, $data)
        )) {
            $this->certService->delete($participant->certificate_path);
            $data['certificate_path'] = null;
        }
        $participant->update($data);

        return back()->with('success', 'Attendance saved. Certificate generation remains pending until evaluation is complete.');
    }

    /** Save attendance + hours for an individually-added student participant. */
    public function saveStudentAttendance(Request $request, Activity $activity, ActivityParticipant $participant)
    {
        $this->authorizeManage($activity);
        abort_unless(
            $participant->activity_id === $activity->id && $participant->participant_type === 'student',
            404
        );

        $attendance = ActivityStudentAttendance::where('activity_id', $activity->id)
            ->where('participant_id', $participant->participant_id)
            ->firstOrFail();

        $data = $request->validate([
            'attended'                       => 'required|in:yes,no',
            'hours_attended'                 => 'nullable|numeric|min:0|max:999.99',
            'daily'                          => 'nullable|array',
            'daily.*.date'                   => 'required_with:daily|date',
            'daily.*.attended'               => 'required_with:daily|in:yes,no',
            'daily.*.hours_attended'         => 'nullable|numeric|min:0|max:999.99',
        ]);

        if ($activity->isMultiDay() && ! empty($data['daily'])) {
            $data = array_merge(
                $data,
                $this->applyDailyAttendance($activity, 'student', $participant->participant_id, $data['daily'])
            );
        }
        unset($data['daily']);

        if ($attendance->certificate_path && (
            ! $this->evaluationEligibility->hasEvaluated($activity, 'student', $participant->participant_id)
            || $this->shouldInvalidateCertificate($attendance, $data)
        )) {
            $this->certService->delete($attendance->certificate_path);
            $data['certificate_path'] = null;
        }
        $attendance->update($data);

        $this->syncHomeroom($activity);

        return back()->with('success', 'Attendance saved. Certificate generation remains pending until evaluation is complete.');
    }

    /** SWR-2026-0045: push the saved AMS attendance into the advisers' Homeroom activity attendance. */
    private function syncHomeroom(Activity $activity): void
    {
        try {
            app(\App\Services\HomeroomAttendance\AmsActivityHomeroomSync::class)->sync($activity, (int) auth()->id());
        } catch (\Throwable $e) {
            report($e);   // never fail the organiser's save over the sync
        }
    }

    // ── Student Attendance ────────────────────────────────────────────────────

    public function sectionStudents(Activity $activity, ActivityParticipant $participant)
    {
        $this->authorizeView($activity);
        abort_unless(
            $participant->activity_id === $activity->id && $participant->participant_type === 'section',
            404
        );

        $studentIds = DB::table('section_students')
            ->where('sectionid', $participant->participant_id)
            ->pluck('studentid');

        $currentSchoolYearId = SchoolYear::where('is_current', true)->value('id');
        $withdrawnIds = StudentEnrollment::where('school_year_id', $currentSchoolYearId)
            ->where('status', 'withdrawn')
            ->whereIn('student_id', $studentIds)
            ->pluck('student_id');

        $studentIds = $studentIds->diff($withdrawnIds)->values();

        $attendance = ActivityStudentAttendance::where('activity_id', $activity->id)
            ->whereIn('participant_id', $studentIds)
            ->get()
            ->keyBy('participant_id');
        $evaluations = $this->evaluationEligibility->evaluatedMap($activity);

        $attendanceDays = $activity->isMultiDay()
            ? ActivityAttendanceDay::where('activity_id', $activity->id)
                ->where('participant_type', 'student')
                ->whereIn('participant_id', $studentIds)
                ->get()
                ->groupBy('participant_id')
            : collect();

        $students = Student::whereIn('id', $studentIds)
            ->when(StudentOrder::bySex(StudentOrder::ALPHA), StudentOrder::sexFirst('sex'))
            ->orderBy('lastname')
            ->orderBy('firstname')
            ->get(['id', 'firstname', 'lastname', 'middlename', 'student_email']);

        return response()->json(
            $students->map(fn($s) => [
                'id'             => $s->id,
                'name'           => $s->full_name,
                'attended'       => $attendance[$s->id]?->attended ?? 'no',
                'hours_attended' => $attendance[$s->id]?->hours_attended ?? '0.00',
                'attendance_id'  => $attendance[$s->id]?->id,
                'evaluated'      => isset($evaluations['student:' . $s->id]),
                'has_certificate' => (bool) $attendance[$s->id]?->certificate_path,
                'daily'          => $attendanceDays->get($s->id, collect())
                    ->mapWithKeys(fn ($row) => [$row->date => ['attended' => $row->attended, 'hours' => (float) $row->hours_attended]]),
            ])->values()
        );
    }

    /** Bulk save student attendance for a section. */
    public function saveSectionAttendance(Request $request, Activity $activity, ActivityParticipant $participant)
    {
        $this->authorizeManage($activity);
        abort_unless(
            $participant->activity_id === $activity->id && $participant->participant_type === 'section',
            404
        );

        $data = $request->validate([
            'students'                          => 'required|array',
            'students.*.attendance_id'          => 'required|integer',
            'students.*.attended'               => 'required|in:yes,no',
            'students.*.hours_attended'         => 'nullable|numeric|min:0|max:999.99',
            'students.*.student_id'             => 'required|integer',
            'students.*.daily'                  => 'nullable|array',
            'students.*.daily.*.date'           => 'required_with:students.*.daily|date',
            'students.*.daily.*.attended'       => 'required_with:students.*.daily|in:yes,no',
            'students.*.daily.*.hours_attended' => 'nullable|numeric|min:0|max:999.99',
        ]);

        foreach ($data['students'] as $row) {
            $attendance = ActivityStudentAttendance::where('activity_id', $activity->id)
                ->where('id', $row['attendance_id'])
                ->where('participant_id', $row['student_id'])
                ->first();
            if (!$attendance) continue;

            $attendanceData = [
                'attended'       => $row['attended'],
                'hours_attended' => $row['hours_attended'] ?? 0,
            ];

            if ($activity->isMultiDay() && ! empty($row['daily'])) {
                $attendanceData = array_merge(
                    $attendanceData,
                    $this->applyDailyAttendance($activity, 'student', $row['student_id'], $row['daily'])
                );
            }

            if ($attendance->certificate_path && (
                ! $this->evaluationEligibility->hasEvaluated($activity, 'student', $attendance->participant_id)
                || $this->shouldInvalidateCertificate($attendance, $attendanceData)
            )) {
                $this->certService->delete($attendance->certificate_path);
                $attendanceData['certificate_path'] = null;
            }
            $attendance->update($attendanceData);
        }

        $this->syncHomeroom($activity);

        return back()->with('success', 'Attendance saved. Certificates are generated only for students who have completed the evaluation.');
    }

    /**
     * Upserts per-day attendance rows for one participant and returns the
     * recomputed rollup: present on any day → 'yes'; hours summed across
     * days actually marked present. Callers only invoke this for multi-day
     * activities — single-day activities keep using the plain scalar fields.
     */
    private function applyDailyAttendance(Activity $activity, string $participantType, int $participantId, array $daily): array
    {
        DB::transaction(function () use ($activity, $participantType, $participantId, $daily) {
            foreach ($daily as $day) {
                ActivityAttendanceDay::updateOrCreate(
                    [
                        'activity_id'      => $activity->id,
                        'participant_type' => $participantType,
                        'participant_id'   => $participantId,
                        'date'             => $day['date'],
                    ],
                    [
                        'attended'       => $day['attended'],
                        'hours_attended' => $day['hours_attended'] ?? 0,
                    ]
                );
            }
        });

        $rows = ActivityAttendanceDay::where('activity_id', $activity->id)
            ->where('participant_type', $participantType)
            ->where('participant_id', $participantId)
            ->get();

        return [
            'attended'       => $rows->contains('attended', 'yes') ? 'yes' : 'no',
            'hours_attended' => (float) $rows->where('attended', 'yes')->sum('hours_attended'),
        ];
    }

    private function shouldInvalidateCertificate($record, array $newAttendance): bool
    {
        if (! $record->certificate_path) return false;

        return $newAttendance['attended'] !== 'yes'
            || $record->attended !== $newAttendance['attended']
            || (float) $record->hours_attended !== (float) ($newAttendance['hours_attended'] ?? 0);
    }

    // ── Authorization ─────────────────────────────────────────────────────────

    private function abilities(Activity $activity): array
    {
        $user = Auth::user();
        if ($user->isSuperAdmin()) return [true, true];

        $isOwner       = $activity->user_id === $user->id;
        $isCoProponent = $activity->relationLoaded('coProponents')
            ? $activity->coProponents->contains('employee_id', $user->id)
            : ActivityCoProponent::where('activity_id', $activity->id)->where('employee_id', $user->id)->exists();

        return [$isOwner, $isOwner || $isCoProponent];
    }

    private function authorizeView(Activity $activity): void
    {
        $user = Auth::user();
        if ($user->isSuperAdmin() || $user->hasAnyPermission(['activities.view_all', 'activities.monitor', 'activities.evaluation_committee'])) return;

        $isOwner = $activity->user_id === $user->id;
        $isCo    = ActivityCoProponent::where('activity_id', $activity->id)->where('employee_id', $user->id)->exists();
        if (!$isOwner && !$isCo) abort(403);
    }

    private function authorizeEdit(Activity $activity): void
    {
        $user = Auth::user();
        if ($user->isSuperAdmin()) return;
        if ($activity->user_id !== $user->id) abort(403);
    }

    private function authorizeManage(Activity $activity): void
    {
        $user = Auth::user();
        if ($user->isSuperAdmin()) return;

        $isOwner = $activity->user_id === $user->id;
        $isCo    = ActivityCoProponent::where('activity_id', $activity->id)->where('employee_id', $user->id)->exists();
        if (!$isOwner && !$isCo) abort(403);
    }

    private function requireManage(): void
    {
        $user = Auth::user();
        if (!$user->isSuperAdmin() && !$user->hasPermission('activities.manage')) abort(403);
    }

    private function canToggleEvaluationPeriod(Activity $activity): bool
    {
        $user = Auth::user();
        if ($user->isSuperAdmin() || $user->hasPermission('activities.evaluation_committee')) {
            return true;
        }

        $isOwner = $activity->user_id === $user->id;
        $isCo    = ActivityCoProponent::where('activity_id', $activity->id)->where('employee_id', $user->id)->exists();

        return $isOwner || $isCo;
    }

    private function authorizeEvaluationPeriod(Activity $activity): void
    {
        abort_unless($this->canToggleEvaluationPeriod($activity), 403);
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private function validated(Request $request): array
    {
        // MySQL TIME columns are returned as HH:MM:SS, while browser time
        // inputs normally submit HH:MM. Normalize either representation before
        // applying the single canonical validation format.
        foreach (['start_time', 'end_time'] as $field) {
            $value = $request->input($field);
            if (is_string($value) && preg_match('/^\d{2}:\d{2}:00$/', $value)) {
                $request->merge([$field => substr($value, 0, 5)]);
            }
        }

        // Speakers are mandatory for Training/Workshop/Seminar and for in-house
        // activities flagged has_speakers; otherwise the list is dropped.
        $needsSpeakers = $request->input('activity_type') === Activity::TYPE_TRAINING_WORKSHOP_SEMINAR
            || $request->boolean('has_speakers');

        return $request->validate([
            'title'           => 'required|string|max:255',
            'activity_type'   => 'required|in:in_house,training_workshop_seminar',
            'has_speakers'    => 'nullable|boolean',
            'start_date'      => 'required|date',
            'start_time'      => 'nullable|date_format:H:i',
            'end_date'        => 'required|date|after_or_equal:start_date',
            'end_time'        => 'nullable|date_format:H:i',
            'total_hours'     => 'nullable|string|max:25',
            'venue'           => 'nullable|string|max:255',
            'resource_person' => 'nullable|string|max:255',
            'what_to_bring'   => 'nullable|string|max:5000',

            'meal_plans'             => 'nullable|array',
            'meal_plans.*.date'      => 'required|date',
            'meal_plans.*.am_snacks' => 'nullable|boolean',
            'meal_plans.*.lunch'     => 'nullable|boolean',
            'meal_plans.*.pm_snacks' => 'nullable|boolean',
            'meal_plans.*.dinner'    => 'nullable|boolean',

            'speakers'               => $needsSpeakers ? 'required|array|min:1' : 'exclude',
            'speakers.*.id'          => 'nullable|integer',
            'speakers.*.name'        => 'required|string|max:255',
            'speakers.*.designation' => 'nullable|string|max:255',
            'speakers.*.topic'       => 'nullable|string|max:255',

            // base64 data URIs — Cloudflare WAF blocks multipart/form-data uploads
            // 14,000,000 base64 chars ≈ a 10 MB file
            'banner'                 => 'nullable|string|max:' . self::MAX_ATTACHMENT_CHARS,
            'special_order'          => 'nullable|string|max:' . self::MAX_ATTACHMENT_CHARS,
            'activity_report'        => 'nullable|string|max:' . self::MAX_ATTACHMENT_CHARS,
            'official_documentation' => 'nullable|string|max:' . self::MAX_ATTACHMENT_CHARS,
        ], [
            'banner.max'                 => 'The banner must be 10 MB or smaller.',
            'special_order.max'          => 'The special order must be 10 MB or smaller.',
            'activity_report.max'        => 'The activity report must be 10 MB or smaller.',
            'official_documentation.max' => 'The official documentation must be 10 MB or smaller.',
        ]);
    }

    private function syncMealPlans(Activity $activity, array $mealPlans): void
    {
        $activity->mealPlans()->delete();

        foreach ($mealPlans as $mp) {
            if (empty($mp['am_snacks']) && empty($mp['lunch']) && empty($mp['pm_snacks']) && empty($mp['dinner'])) {
                continue;
            }
            $activity->mealPlans()->create([
                'date'      => $mp['date'],
                'am_snacks' => (bool) ($mp['am_snacks'] ?? false),
                'lunch'     => (bool) ($mp['lunch'] ?? false),
                'pm_snacks' => (bool) ($mp['pm_snacks'] ?? false),
                'dinner'    => (bool) ($mp['dinner'] ?? false),
            ]);
        }
    }

    /**
     * Updates/creates speakers by id where possible and only removes ones no
     * longer present, so existing speaker evaluations aren't wiped out by an
     * unrelated edit to the speaker list (removing a speaker cascades their
     * evaluations, which is intentional).
     */
    private function syncSpeakers(Activity $activity, array $speakers): void
    {
        $keepIds = [];

        foreach ($speakers as $i => $sp) {
            if (empty($sp['name'])) continue;

            $attrs = [
                'name'        => $sp['name'],
                'designation' => $sp['designation'] ?? null,
                'topic'       => $sp['topic'] ?? null,
                'sort_order'  => $i,
            ];

            $speaker = !empty($sp['id']) ? $activity->speakers()->find($sp['id']) : null;
            if ($speaker) {
                $speaker->update($attrs);
            } else {
                $speaker = $activity->speakers()->create($attrs);
            }
            $keepIds[] = $speaker->id;
        }

        $activity->speakers()->whereNotIn('id', $keepIds ?: [0])->delete();
    }

    /**
     * @throws \Illuminate\Validation\ValidationException with the failing field's
     *         name as the error key, so the form can highlight exactly which
     *         attachment failed instead of a generic message.
     */
    private function handleUploads(Request $request, Activity $activity, ?Activity $existing = null): array
    {
        $paths = [];
        foreach (self::FILE_FIELDS as $field) {
            $dataUri = $request->input($field);
            if ($dataUri && str_starts_with($dataUri, 'data:')) {
                try {
                    $encoded = $this->fileService->uploadBase64File($activity->id, $field, $dataUri);
                } catch (\RuntimeException $e) {
                    // The user only sees a generic message; keep the real reason for diagnosis.
                    logger()->error('AMS attachment upload failed', [
                        'activity_id' => $activity->id,
                        'field'       => $field,
                        'mime'        => substr($dataUri, 0, (int) strpos($dataUri, ';') ?: 30),
                        'size_chars'  => strlen($dataUri),
                        'error'       => $e->getMessage(),
                    ]);
                    throw ValidationException::withMessages([
                        $field => 'Failed to upload this file. Please try again or contact support.',
                    ]);
                }
                if ($existing && $existing->$field) {
                    $this->fileService->delete($existing->$field);
                }
                $paths[$field] = $encoded;
            }
        }
        return $paths;
    }

    private function resolveFileUrl(?string $stored, Activity $activity, string $field): ?string
    {
        if (!$stored) return null;
        if (str_starts_with($stored, 's3.')) {
            return route('ams.activities.file', [$activity->id, $field]);
        }
        // Legacy pre-refactor uploads still on Storage::disk('public')
        return Storage::disk('public')->url($stored);
    }

    private function mapActivity(Activity $a): array
    {
        return [
            'id'                     => $a->id,
            'title'                  => $a->title,
            'activity_type'          => $a->activity_type,
            'has_speakers'           => (bool) $a->has_speakers,
            'start_date'             => $a->start_date?->toDateString(),
            'start_time'             => $a->start_time,
            'end_date'               => $a->end_date?->toDateString(),
            'end_time'               => $a->end_time,
            'total_hours'            => $a->total_hours,
            'venue'                  => $a->venue,
            'resource_person'        => $a->resource_person,
            'what_to_bring'          => $a->what_to_bring,
            'banner'                 => $this->resolveFileUrl($a->banner, $a, 'banner'),
            'special_order'          => $this->resolveFileUrl($a->special_order, $a, 'special_order'),
            'activity_report'        => $this->resolveFileUrl($a->activity_report, $a, 'activity_report'),
            'official_documentation' => $this->resolveFileUrl($a->official_documentation, $a, 'official_documentation'),
            'evaluation_open'              => (bool) $a->evaluation_open,
            'evaluation_status_changed_at' => $a->evaluation_status_changed_at?->toDateTimeString(),
            'evaluation_status_changed_by' => $a->relationLoaded('statusChangedBy') ? $a->statusChangedBy?->name : null,
            'status'                => $a->status,
            'status_reason'         => $a->status_reason,
            'status_changed_at'     => $a->status_changed_at?->toDateTimeString(),
            'status_changed_by'     => $a->relationLoaded('lifecycleStatusChangedBy') ? $a->lifecycleStatusChangedBy?->name : null,
            'is_multi_day'     => $a->isMultiDay(),
            'attendance_days'  => $a->attendanceDayList(),
            'creator'                => $a->relationLoaded('creator') && $a->creator
                ? ['id' => $a->creator->id, 'name' => $a->creator->name]
                : null,
            'co_proponents'          => $a->relationLoaded('coProponents')
                ? $a->coProponents->map(fn($cp) => [
                    'id'          => $cp->id,
                    'employee_id' => $cp->employee_id,
                    'name'        => $cp->employee?->name,
                ])->values()->all()
                : [],
            'meal_plans'             => $a->relationLoaded('mealPlans')
                ? $a->mealPlans->map(fn($mp) => [
                    'id'        => $mp->id,
                    'date'      => $mp->date->toDateString(),
                    'am_snacks' => $mp->am_snacks,
                    'lunch'     => $mp->lunch,
                    'pm_snacks' => $mp->pm_snacks,
                    'dinner'    => $mp->dinner,
                ])->values()->all()
                : [],
            'speakers'               => $a->relationLoaded('speakers')
                ? $a->speakers->map(fn($s) => [
                    'id'          => $s->id,
                    'name'        => $s->name,
                    'designation' => $s->designation,
                    'topic'       => $s->topic,
                ])->values()->all()
                : [],
        ];
    }

    private function buildEvaluationSummary(Activity $activity): array
    {
        return $this->evalSummaryService->build($activity);
    }

    /** QR code + URL letting walk-in (non-participant) attendees submit an evaluation. */
    private function buildWalkinEvalQr(Activity $activity): array
    {
        $url   = url(route('ams.activities.evaluate.walkin.show', [$activity->id, $activity->qr_token]));
        $qrSvg = \SimpleSoftwareIO\QrCode\Facades\QrCode::size(150)->generate($url);

        return [
            'url'    => $url,
            'qrData' => 'data:image/svg+xml;base64,' . base64_encode($qrSvg),
        ];
    }

    private function employeeList(): array
    {
        return User::employees()->where('status', '<>', 'inactive')->orderBy('name')->get(['id', 'name'])->toArray();
    }

    private function sectionList(): array
    {
        $currentSY = SchoolYear::where('is_current', true)->first();
        if (! $currentSY) {
            return [];
        }

        return Section::where('school_year_id', $currentSY->id)
            ->where('is_active', true)
            ->orderBy('levelid')->orderBy('sectionname')
            ->get(['id', 'sectionname', 'levelid'])
            ->map(fn($s) => ['id' => $s->id, 'label' => "Grade {$s->levelid} — {$s->sectionname}"])
            ->toArray();
    }

    private function studentList(): array
    {
        $currentSY = SchoolYear::where('is_current', true)->first();
        if (! $currentSY) {
            return [];
        }

        return StudentEnrollment::active()->forSchoolYear($currentSY->id)
            ->with('student:id,lastname,firstname,middlename,pisaysystemID,student_email')
            ->get()
            ->filter(fn ($e) => $e->student)
            ->map(fn ($e) => [
                'id'         => $e->student->id,
                'full_name'  => $e->student->full_name,
                'id_number'  => $e->student->pisaysystemID,
                'grade_level' => $e->grade_level,
            ])
            ->values()
            ->toArray();
    }
}
