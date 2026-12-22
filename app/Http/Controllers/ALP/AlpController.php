<?php

namespace App\Http\Controllers\ALP;

use App\Http\Controllers\Controller;
use App\Models\ALP\AlpActivity;
use App\Models\ALP\AlpAttendance;
use App\Models\ALP\AlpDocument;
use App\Models\ALP\AlpFinancialEntry;
use App\Models\ALP\AlpMembership;
use App\Models\ALP\AlpOfficer;
use App\Models\ALP\AlpProgramCycle;
use App\Models\ALP\AlpReport;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\Registrar\StudentAcademicStanding;
use App\Models\Registrar\StudentEnrollment;
use App\Services\ALP\AlpAccessService;
use App\Services\ALP\AlpAmsIntegrationService;
use App\Services\ALP\AlpNameFormatter;
use App\Services\ALP\AlpOfficerResolver;
use App\Services\ALP\AlpComplianceService;
use App\Services\ALP\AlpRichText;
use App\Services\ALP\AlpFileService;
use App\Services\ALP\AlpProgramSyncService;
use App\Services\ALP\AlpRosterService;
use App\Services\ALP\AlpWorkflowService;
use App\Services\NotificationService;
use App\Services\SnapshotService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class AlpController extends Controller
{
    public function __construct(
        private AlpAccessService $access,
        private AlpComplianceService $compliance,
        private AlpProgramSyncService $sync,
        private AlpWorkflowService $workflow,
        private AlpAmsIntegrationService $ams,
        private AlpFileService $files,
        private AlpRosterService $roster,
        private SnapshotService $snapshots,
    ) {}

    public function index(Request $request)
    {
        $user = $request->user();
        $schoolYears = SchoolYear::orderByDesc('name')->get(['id', 'name', 'is_current']);
        $schoolYearId = $request->integer('school_year_id') ?: $schoolYears->firstWhere('is_current', true)?->id;
        $elevated = $user->isSuperAdmin() || $user->hasAnyPermission(['alp.manage', 'alp.coordinate', 'alp.registrar-certify', 'alp.approve', 'alp.reports', 'alp.audit']);

        $cycles = AlpProgramCycle::query()
            ->with(['program:id,code,name,status', 'schoolYear:id,name,is_current', 'adviser:id,name'])
            ->withCount([
                'memberships as active_members_count' => fn ($q) => $q->where('status', 'active'),
                'officers', 'activities',
            ])
            ->when($schoolYearId, fn ($q) => $q->where('school_year_id', $schoolYearId))
            ->when(! $elevated, fn ($q) => $q->where(fn ($scope) => $scope->where('adviser_id', $user->id)->orWhere('coordinator_id', $user->id)))
            ->orderBy('status')
            ->get();

        $requiredStudentCount = StudentEnrollment::query()
            ->where('school_year_id', $schoolYearId)
            ->where('status', 'enrolled')
            ->whereBetween('grade_level', [7, 10])
            ->count();
        $assignedRequiredCount = AlpMembership::query()
            ->where('school_year_id', $schoolYearId)
            ->where('status', 'active')
            ->whereHas('enrollment', fn ($q) => $q->whereBetween('grade_level', [7, 10]))
            ->count();

        return Inertia::render('CID/ALP/Index', [
            'cycles' => $cycles,
            'schoolYears' => $schoolYears,
            'selectedSchoolYearId' => $schoolYearId,
            'stats' => [
                'programs' => $cycles->count(),
                'accredited' => $cycles->where('status', 'accredited')->count(),
                'members' => $cycles->sum('active_members_count'),
                'unassignedRequired' => max(0, $requiredStudentCount - $assignedRequiredCount),
            ],
            'canSync' => $user->isSuperAdmin() || $user->hasAnyPermission(['alp.manage', 'alp.coordinate']),
            'seaap' => app(\App\Services\Seaap\SeaapAccess::class)->canViewAll($user) ? app(\App\Services\Seaap\ProgressService::class)->open() : null,
            'canRemindSeaap' => app(\App\Services\Seaap\SeaapAccess::class)->canManage($user),
            'canSeaap' => app(\App\Services\Seaap\SeaapAccess::class)->canViewAll($user)
                || \App\Models\ALP\AlpProgramCycle::where('adviser_id', $user->id)->exists(),
        ]);
    }

    /**
     * Cross-club schedule of ALP activities for a school year. Unlike index()'s
     * cycle list, this is intentionally NOT scoped to the viewer's own club —
     * any user with ALP access can see every club's planned/approved/completed
     * activities, so advisers and coordinators can spot conflicts and avoid
     * double-booking shared venues across programs.
     */
    public function calendar(Request $request)
    {
        $schoolYears = SchoolYear::orderByDesc('name')->get(['id', 'name', 'is_current']);
        $schoolYearId = $request->integer('school_year_id') ?: $schoolYears->firstWhere('is_current', true)?->id;

        $activities = AlpActivity::query()
            ->whereHas('cycle', fn ($q) => $q->where('school_year_id', $schoolYearId))
            ->with('cycle.program:id,code,name')
            ->orderBy('start_date')
            ->get([
                'id', 'alp_program_cycle_id', 'title', 'activity_type', 'start_date', 'start_time',
                'end_date', 'end_time', 'venue', 'is_off_campus', 'status',
            ])
            ->map(fn (AlpActivity $activity) => [
                'id' => $activity->id,
                'cycle_id' => $activity->alp_program_cycle_id,
                'title' => $activity->title,
                'activity_type' => $activity->activity_type,
                'start_date' => $activity->start_date?->format('Y-m-d'),
                'start_time' => $activity->start_time,
                'end_date' => $activity->end_date?->format('Y-m-d'),
                'end_time' => $activity->end_time,
                'venue' => $activity->venue,
                'is_off_campus' => $activity->is_off_campus,
                'status' => $activity->status,
                'program_code' => $activity->cycle->program->code,
                'program_name' => $activity->cycle->program->name,
            ])->values();

        return Inertia::render('CID/ALP/Calendar', [
            'activities' => $activities,
            'schoolYears' => $schoolYears,
            'selectedSchoolYearId' => $schoolYearId,
            'clubs' => $activities->pluck('program_name', 'program_code')->map(fn ($name, $code) => ['code' => $code, 'name' => $name])->values(),
        ]);
    }

    public function membersIndex(Request $request)
    {
        $schoolYears = SchoolYear::orderByDesc('name')->get(['id', 'name', 'is_current']);
        $schoolYearId = $request->integer('school_year_id') ?: $schoolYears->firstWhere('is_current', true)?->id;

        return Inertia::render('CID/ALP/Members', [
            'members' => $this->roster->activeMembers($schoolYearId, $request->user()),
            'schoolYears' => $schoolYears,
            'selectedSchoolYearId' => $schoolYearId,
        ]);
    }

    public function unassignedIndex(Request $request)
    {
        $schoolYears = SchoolYear::orderByDesc('name')->get(['id', 'name', 'is_current']);
        $schoolYearId = $request->integer('school_year_id') ?: $schoolYears->firstWhere('is_current', true)?->id;

        return Inertia::render('CID/ALP/Unassigned', [
            'students' => $this->roster->unassignedGrades7To10($schoolYearId),
            'schoolYears' => $schoolYears,
            'selectedSchoolYearId' => $schoolYearId,
        ]);
    }

    public function sync(Request $request)
    {
        abort_unless($request->user()->isSuperAdmin() || $request->user()->hasAnyPermission(['alp.manage', 'alp.coordinate']), 403);
        $cycles = $this->sync->syncCurrentSchoolYear($request->user());

        return back()->with('success', "Synchronized {$cycles->count()} ALP program(s) from current ALA adviser designations.");
    }

    public function show(Request $request, AlpProgramCycle $cycle)
    {
        $this->access->authorizeView($request->user(), $cycle);
        $cycle->load([
            'program.designation:id,code,name', 'schoolYear:id,name,is_current', 'adviser:id,name,email', 'coordinator:id,name,email',
            'memberships' => fn ($q) => $q->with(['student:id,firstname,lastname,middlename,sex,pisaysystemID', 'enrollment.section:id,sectionname,levelid'])->orderBy('id'),
            'officers.membership.student:id,firstname,lastname,middlename,sex,pisaysystemID', 'officers.certifier:id,name',
            'documents', 'activities.amsActivity:id,title', 'sessions.attendance', 'financialEntries', 'reports',
            'activityLogs.actor:id,name', 'approvalSnapshots',
        ]);
        $classList = app(\App\Services\StudentSignature\ClassListSigningService::class);
        $signedDates = $classList->signedDates($cycle);
        $cycle->memberships->each(function ($membership) use ($signedDates) {
            $membership->student?->append('full_name');
            $membership->setAttribute('class_list_signed', isset($signedDates[$membership->id]));
            $membership->setAttribute('class_list_signed_at', ($signedDates[$membership->id] ?? null)?->toIso8601String());
        });
        $cycle->officers->each(fn ($officer) => $officer->membership?->student?->append('full_name'));

        $balances = $this->financialSummary($cycle);
        $attendanceSummary = $this->attendanceSummary($cycle);

        $headOfficer = app(AlpOfficerResolver::class)->officerFor($cycle, 'president');

        $signing = app(\App\Services\ALP\AlpReportSigningService::class);
        $reportSigning = $cycle->reports->filter(fn ($r) => $signing->hasChain($r))->mapWithKeys(fn ($r) => [$r->id => [
            'stages' => $signing->status($r),
            'canSign' => $signing->canSign($r, $request->user()),
        ]]);
        $periods = app(\App\Services\ALP\AlpReportPeriod::class);
        $cycle->reports->each(fn ($r) => $r->setAttribute('subject', \App\Services\ALP\AlpReportSigningService::subject($r)));

        return Inertia::render('CID/ALP/Show', [
            'cycle' => $cycle,
            'activityForms' => $this->activityFormStates($cycle, $signing),
            // What the printed forms will show for the head officer (a null name prints a blank line).
            'headOfficer' => [
                'title' => $cycle->headOfficerTitle(),
                'name' => AlpNameFormatter::format($headOfficer?->membership?->student?->full_name),
                'officer_id' => $headOfficer?->id,
            ],
            'classListProgress' => $classList->progress($cycle),
            'officerSignatureStatus' => app(\App\Services\StudentSignature\OfficerFormSigningService::class)->statusFor($cycle),
            'checklist' => $this->compliance->checklist($cycle),
            'awards' => $cycle->awards()->orderByDesc('date_received')->orderByDesc('id')->get(),
            'awardOptions' => [
                'classifications' => \App\Models\ALP\AlpAward::CLASSIFICATIONS, 'placements' => \App\Models\ALP\AlpAward::PLACEMENTS,
                'levels' => \App\Models\ALP\AlpAward::LEVELS, 'fields' => \App\Models\ALP\AlpAward::FIELDS,
            ],
            'yearEndDeficiencies' => $this->compliance->yearEndDeficiencies($cycle),
            'financialSummary' => $balances,
            'attendanceSummary' => $attendanceSummary,
            'reportSigning' => $reportSigning,
            'anecdotals' => $this->access->canManage($request->user(), $cycle) || (int) $cycle->coordinator_id === (int) $request->user()->id
                ? app(\App\Services\ALP\AlpAnecdotalService::class)->listFor($cycle) : [],
            'isAdviser' => (int) $cycle->adviser_id === (int) $request->user()->id,
            'certificates' => app(\App\Services\ALP\AlpCertificateService::class)->overview($cycle, $request->user()),
            'reportRemarks' => AlpReport::ACTIVITY_REMARKS,
            'reportPeriods' => collect(['accomplishment', 'attendance_summary', 'attendance_infractions', 'financial', 'coordinator', 'adviser_evaluation'])
                ->mapWithKeys(fn ($type) => [$type => $periods->options($cycle->schoolYear, $type)]),
            'riskChecklistItems' => AlpComplianceService::RISK_CHECKLIST_ITEMS,
            'letterSectionLimit' => AlpComplianceService::LETTER_SECTION_MAX_CHARS,
            'letterSectionFields' => AlpComplianceService::LETTER_SECTION_FIELDS,
            'richFields' => AlpComplianceService::RICH_FIELDS,
            'fieldOrder' => collect(array_keys(AlpComplianceService::REQUIRED_DOCUMENTS))->mapWithKeys(fn ($type) => [$type => $this->compliance->fieldOrder($type)])->all(),
            'fieldMeta' => AlpComplianceService::FIELD_META,
            'radioFields' => AlpComplianceService::RADIO_FIELDS,
            'abilities' => [
                'manage' => $this->access->canManage($request->user(), $cycle),
                'coordinate' => $request->user()->isSuperAdmin() || $request->user()->hasAnyPermission(['alp.manage', 'alp.coordinate']) || (int) $cycle->coordinator_id === (int) $request->user()->id,
                'certify' => $request->user()->isSuperAdmin() || $request->user()->hasPermission('alp.registrar-certify'),
                'recommend' => $this->access->isDsaChief($request->user()),
                'approve' => $this->access->isCampusDirector($request->user()),
                'return' => $this->access->canReturn($request->user(), $cycle),
                'lateRecommend' => $this->access->actingAction($request->user(), $cycle) === 'late_recommend',
                'activityApprove' => $request->user()->isSuperAdmin() || $request->user()->hasPermission('alp.approve'),
                'reports' => $request->user()->isSuperAdmin() || $request->user()->hasAnyPermission(['alp.reports', 'alp.coordinate', 'alp.manage']),
            ],
            'hasPin' => ! empty($request->user()->signature_pin),
            'signatureUri' => app(\App\Services\DigitalSignatureService::class)->getSignatureDataUri($request->user()),
            'integrationLinks' => [
                ['label' => 'Activity Management', 'href' => route('ams.activities.index')],
                ['label' => 'IPCR Accomplishments', 'href' => route('my-accomplishments.index')],
                ['label' => 'Facility Requests', 'href' => route('facility-requests.index')],
                ['label' => 'Vehicle Requests', 'href' => route('vehicle-requests.index')],
                ['label' => 'IT Job Requests', 'href' => route('jobrequests.index')],
            ],
        ]);
    }

    /**
     * Where each activity stands on its Activity Proposal and Activity Report, for the stepper on the Activities tab.
     *
     * @return array<int, array<string, array{id: int, status: string, form_no: ?string, next: ?string, pdf_url: string}|null>>
     */
    private function activityFormStates(AlpProgramCycle $cycle, \App\Services\ALP\AlpReportSigningService $signing): array
    {
        $out = [];
        foreach ($cycle->reports->filter(fn ($r) => $r->isActivityForm() && $r->alp_activity_id) as $r) {
            $out[$r->alp_activity_id][$r->report_type === 'activity_proposal' ? 'proposal' : 'report'] = [
                'id' => $r->id, 'status' => $r->status, 'form_no' => $r->form_no,
                'next' => $r->status === 'submitted' ? ($signing->nextStage($r)['label'] ?? null) : null,
                'pdf_url' => route('alp.activity-forms.pdf', $r->id),
            ];
        }

        return $out;
    }

    public function updateProgram(Request $request, AlpProgramCycle $cycle)
    {
        $this->access->authorizeManage($request->user(), $cycle);
        $data = $request->validate([
            'name' => 'required|string|max:255', 'head_officer_title' => 'nullable|string|max:60', 'nature' => 'nullable|string|max:5000',
            'mission' => 'nullable|string|max:5000', 'objectives' => 'nullable|array|max:20',
            'objectives.*' => 'required|string|max:1000',
        ]);
        $data['head_officer_title'] = trim((string) ($data['head_officer_title'] ?? '')) ?: null;
        $cycle->program->update($data);
        $this->workflow->log($cycle, $request->user(), 'program_updated', $cycle->program);

        return back()->with('success', 'ALP profile updated.');
    }

    public function searchStudents(Request $request, AlpProgramCycle $cycle)
    {
        $this->access->authorizeManage($request->user(), $cycle);
        $search = trim((string) $request->query('search'));
        if (mb_strlen($search) < 2) {
            return response()->json([]);
        }

        $enrollments = StudentEnrollment::query()
            ->where('school_year_id', $cycle->school_year_id)->where('status', 'enrolled')
            ->whereBetween('grade_level', [7, 10])
            ->whereHas('student', fn ($q) => $q->where(function ($s) use ($search) {
                $s->where('firstname', 'like', "%{$search}%")
                    ->orWhere('lastname', 'like', "%{$search}%")
                    ->orWhere('pisaysystemID', 'like', "%{$search}%");
            }))
            ->with(['student:id,firstname,lastname,middlename,sex,pisaysystemID', 'section:id,sectionname,levelid'])
            ->limit(20)->get();

        $assigned = AlpMembership::where('school_year_id', $cycle->school_year_id)
            ->whereIn('student_id', $enrollments->pluck('student_id'))
            ->with('cycle.program:id,name')->get()->keyBy('student_id');

        return response()->json($enrollments->map(fn ($e) => [
            'student_id' => $e->student_id, 'enrollment_id' => $e->id, 'name' => $e->student?->full_name,
            'sex' => $e->student?->sex, 'grade_level' => $e->grade_level, 'section' => $e->section?->sectionname,
            'assigned_program' => $assigned->get($e->student_id)?->cycle?->program?->name,
        ])->values());
    }

    public function storeMembers(Request $request, AlpProgramCycle $cycle)
    {
        $this->access->authorizeManage($request->user(), $cycle);
        abort_if(! in_array($cycle->status, ['draft', 'returned'], true), 422, 'Membership is locked after submission.');
        $data = $request->validate(['student_ids' => 'required|array|min:1', 'student_ids.*' => 'integer|distinct']);
        $enrollments = StudentEnrollment::query()->where('school_year_id', $cycle->school_year_id)
            ->where('status', 'enrolled')->whereIn('student_id', $data['student_ids'])->get()->keyBy('student_id');
        if ($enrollments->count() !== count($data['student_ids'])) {
            throw ValidationException::withMessages(['student_ids' => 'Every selected scholar must have an active enrollment for this school year.']);
        }
        $outOfRange = $enrollments->filter(fn ($e) => $e->grade_level < 7 || $e->grade_level > 10);
        if ($outOfRange->isNotEmpty()) {
            throw ValidationException::withMessages(['student_ids' => 'ALP membership is limited to Grades 7-10. Student #'.$outOfRange->first()->student_id." is Grade {$outOfRange->first()->grade_level}."]);
        }

        DB::transaction(function () use ($cycle, $request, $data, $enrollments) {
            $newMembershipIds = [];
            foreach ($data['student_ids'] as $studentId) {
                $existing = AlpMembership::where('school_year_id', $cycle->school_year_id)->where('student_id', $studentId)->first();
                if ($existing && $existing->alp_program_cycle_id !== $cycle->id) {
                    throw ValidationException::withMessages(['student_ids' => "Student #{$studentId} is already assigned to another ALP."]);
                }
                $membership = AlpMembership::firstOrCreate(
                    ['school_year_id' => $cycle->school_year_id, 'student_id' => $studentId],
                    ['alp_program_cycle_id' => $cycle->id, 'student_enrollment_id' => $enrollments[$studentId]->id, 'joined_at' => now()->toDateString(), 'created_by' => $request->user()->id]
                );
                if ($membership->wasRecentlyCreated) {
                    $newMembershipIds[] = $membership->id;
                }
            }

            // Backfill a default "present" attendance row for every session
            // that already existed on this cycle before this member joined —
            // otherwise their row would be silently missing from every
            // already-created date's attendance grid, since
            // AlpAttendanceController::storeDate() only ever seeds the
            // roster active at the moment a date is added.
            if ($newMembershipIds) {
                $sessionIds = $cycle->sessions()->pluck('id');
                if ($sessionIds->isNotEmpty()) {
                    $now = now();
                    $rows = [];
                    foreach ($sessionIds as $sessionId) {
                        foreach ($newMembershipIds as $membershipId) {
                            $rows[] = [
                                'alp_session_id' => $sessionId, 'alp_membership_id' => $membershipId, 'status' => 'present',
                                'recorded_by' => $request->user()->id, 'created_at' => $now, 'updated_at' => $now,
                            ];
                        }
                    }
                    AlpAttendance::insertOrIgnore($rows);
                }
            }
        });
        $this->workflow->log($cycle, $request->user(), 'members_added', $cycle, ['count' => count($data['student_ids'])]);

        return back()->with('success', 'ALP members added.');
    }

    public function destroyMember(Request $request, AlpProgramCycle $cycle, AlpMembership $membership)
    {
        $this->access->authorizeManage($request->user(), $cycle);
        abort_unless($membership->alp_program_cycle_id === $cycle->id, 404);
        abort_if(! in_array($cycle->status, ['draft', 'returned'], true), 422, 'Membership is locked after submission.');
        $membership->delete();

        return back()->with('success', 'Member removed.');
    }

    /**
     * Remind every ACTIVE member who has not yet e-signed the Official Class List: push (AtlasGo) + email to the
     * school address. At most once per cycle per 6 hours; delivery failures never abort the batch.
     */
    public function remind(Request $request, AlpProgramCycle $cycle)
    {
        $this->access->authorizeManage($request->user(), $cycle);

        $unsigned = app(\App\Services\StudentSignature\ClassListSigningService::class)->progress($cycle)['unsigned_membership_ids'];
        if (! $unsigned) {
            return response()->json(['sent' => 0, 'message' => 'Everyone has already signed the class list.']);
        }
        if (! \Illuminate\Support\Facades\Cache::add('alp-remind:'.$cycle->id, now()->toIso8601String(), now()->addHours(6))) {
            return response()->json(['message' => 'A reminder was already sent recently. You can send another in a few hours.'], 429);
        }

        $push = app(\App\Services\StudentAttendance\StudentPushService::class);
        $sent = 0;
        foreach (AlpMembership::with(['student', 'cycle.program', 'cycle.adviser'])->whereIn('id', $unsigned)->get() as $membership) {
            $sent++;
            try {
                $push->send((int) $membership->student_id, 'Sign your ALP class list', 'Please sign the Official Class List of '.($membership->cycle?->program?->name ?? 'your ALP').'.', ['type' => 'alp_class_list']);
            } catch (\Throwable $e) {
                logger()->warning('ALP class-list push reminder failed', ['student_id' => $membership->student_id, 'error' => $e->getMessage()]);
            }
            $email = trim((string) $membership->student?->student_email);
            if ($email !== '') {
                try {
                    \Illuminate\Support\Facades\Mail::to($email)->send(new \App\Mail\AlpClassListReminderMail($membership));
                } catch (\Throwable $e) {
                    logger()->warning('ALP class-list email reminder failed', ['student_id' => $membership->student_id, 'error' => $e->getMessage()]);
                }
            }
        }
        $this->workflow->log($cycle, $request->user(), 'signature_reminder', $cycle, ['count' => $sent]);

        return response()->json(['sent' => $sent]);
    }

    /** Remind the cycle's President/Treasurer that QMS forms are waiting for their e-signature. */
    public function remindOfficers(Request $request, AlpProgramCycle $cycle)
    {
        $this->access->authorizeManage($request->user(), $cycle);

        $pending = app(\App\Services\StudentSignature\OfficerFormSigningService::class)->pendingByOfficer($cycle);
        if (! $pending) {
            return response()->json(['sent' => 0, 'message' => 'No officer has forms waiting for a signature.']);
        }
        if (! \Illuminate\Support\Facades\Cache::add('alp-remind-officers:'.$cycle->id, now()->toIso8601String(), now()->addHours(6))) {
            return response()->json(['message' => 'A reminder was already sent recently. You can send another in a few hours.'], 429);
        }

        $cycle->loadMissing('program');
        $program = $cycle->program?->name ?? 'your ALP';
        $push = app(\App\Services\StudentAttendance\StudentPushService::class);
        $sent = 0;
        foreach (\App\Models\Student::whereIn('id', array_keys($pending))->get() as $student) {
            $sent++;
            $forms = $pending[$student->id];
            try {
                $push->send((int) $student->id, 'Forms waiting for your signature', count($forms).' ALP form'.(count($forms) === 1 ? '' : 's').' of '.$program.' need your e-signature.', ['type' => 'alp_officer_forms']);
            } catch (\Throwable $e) {
                logger()->warning('ALP officer-form push reminder failed', ['student_id' => $student->id, 'error' => $e->getMessage()]);
            }
            $email = trim((string) $student->student_email);
            if ($email !== '') {
                try {
                    \Illuminate\Support\Facades\Mail::to($email)->send(new \App\Mail\AlpOfficerFormReminderMail($student, $forms, $program));
                } catch (\Throwable $e) {
                    logger()->warning('ALP officer-form email reminder failed', ['student_id' => $student->id, 'error' => $e->getMessage()]);
                }
            }
        }
        $this->workflow->log($cycle, $request->user(), 'officer_signature_reminder', $cycle, ['count' => $sent]);

        return response()->json(['sent' => $sent]);
    }

    public function updateConsent(Request $request, AlpProgramCycle $cycle, AlpMembership $membership)
    {
        $this->access->authorizeManage($request->user(), $cycle);
        abort_unless($membership->alp_program_cycle_id === $cycle->id, 404);
        $data = $request->validate([
            'consent_status' => 'required|in:pending,received,declined',
            'file_base64' => 'nullable|string|max:15000000',
        ]);
        if (! empty($data['file_base64'])) {
            $this->files->delete($membership->consent_file_id);
            $data['consent_file_id'] = $this->files->uploadDataUri("{$cycle->school_year_id}/{$cycle->id}/consents/{$membership->student_id}", $data['file_base64']);
        }
        unset($data['file_base64']);
        $membership->update($data);
        $this->workflow->log($cycle, $request->user(), 'consent_updated', $membership, ['status' => $membership->consent_status]);

        // Uploaded from an inline per-row control on a roster that can have many
        // students — a full Inertia page visit here reloads/re-renders the whole
        // ALP page (all tabs' props) per upload, which is what made this feel
        // slow. Return JSON instead so the frontend can patch just this row.
        return response()->json([
            'message' => 'Parent consent record updated.',
            'membership' => $membership->only(['id', 'consent_status', 'consent_file_id']),
        ]);
    }

    public function updateAccountability(Request $request, AlpProgramCycle $cycle, AlpMembership $membership)
    {
        $this->access->authorizeManage($request->user(), $cycle);
        abort_unless($membership->alp_program_cycle_id === $cycle->id, 404);
        $data = $request->validate(['accountability' => 'nullable|string|max:3000']);
        $membership->update($data);
        $this->workflow->log($cycle, $request->user(), 'member_accountability_updated', $membership);

        return back()->with('success', blank($membership->accountability) ? 'Member accountability cleared.' : 'Member accountability recorded.');
    }

    public function storeOfficer(Request $request, AlpProgramCycle $cycle)
    {
        $this->access->authorizeManage($request->user(), $cycle);
        abort_if(! in_array($cycle->status, ['draft', 'returned'], true), 422, 'Officers are locked after submission.');
        $data = $request->validate([
            'membership_id' => ['required', 'integer', Rule::exists('alp_memberships', 'id')->where('alp_program_cycle_id', $cycle->id)],
            'position' => 'required|string|max:100', 'sort_order' => 'nullable|integer|min:0|max:100',
            'is_president' => 'nullable|boolean',
        ]);
        DB::transaction(function () use ($cycle, $data) {
            $isPresident = (bool) ($data['is_president'] ?? false);
            // Only one officer per cycle signs as ALP President.
            if ($isPresident) {
                AlpOfficer::where('alp_program_cycle_id', $cycle->id)
                    ->where('alp_membership_id', '<>', $data['membership_id'])
                    ->update(['is_president' => false]);
            }
            AlpOfficer::updateOrCreate(
                ['alp_program_cycle_id' => $cycle->id, 'alp_membership_id' => $data['membership_id']],
                ['position' => $data['position'], 'is_president' => $isPresident, 'sort_order' => $data['sort_order'] ?? 0, 'registrar_status' => 'pending', 'registrar_remark' => null, 'certified_by' => null, 'certified_at' => null]
            );
        });

        return back()->with('success', 'Officer saved and queued for Registrar certification.');
    }

    public function destroyOfficer(Request $request, AlpProgramCycle $cycle, AlpOfficer $officer)
    {
        $this->access->authorizeManage($request->user(), $cycle);
        abort_unless($officer->alp_program_cycle_id === $cycle->id, 404);
        abort_if(! in_array($cycle->status, ['draft', 'returned'], true), 422, 'Officers are locked after submission.');
        $officer->loadMissing('membership.student');
        $this->workflow->log($cycle, $request->user(), 'officer_removed', $officer, [
            'officer' => $officer->membership?->student?->full_name, 'position' => $officer->position,
        ]);
        $officer->delete();

        return back()->with('success', 'Officer removed.');
    }

    /**
     * Hands an officer's position to a different active member. The old row is
     * deleted and a fresh one created (rather than re-pointing it) so the
     * Registrar certification and digital signature recorded against the old
     * row can never be attributed to the new officer, who must be certified again.
     */
    public function replaceOfficer(Request $request, AlpProgramCycle $cycle, AlpOfficer $officer)
    {
        $this->access->authorizeManage($request->user(), $cycle);
        abort_unless($officer->alp_program_cycle_id === $cycle->id, 404);
        abort_if(! in_array($cycle->status, ['draft', 'returned'], true), 422, 'Officers are locked after submission.');
        $data = $request->validate([
            'membership_id' => ['required', 'integer', Rule::exists('alp_memberships', 'id')->where('alp_program_cycle_id', $cycle->id)->where('status', 'active')],
        ]);
        if ((int) $data['membership_id'] === (int) $officer->alp_membership_id) {
            throw ValidationException::withMessages(['membership_id' => 'Choose a different member to replace this officer.']);
        }
        if ($cycle->officers()->where('alp_membership_id', $data['membership_id'])->exists()) {
            throw ValidationException::withMessages(['membership_id' => 'That member already holds an officer position.']);
        }

        $officer->loadMissing('membership.student');
        $replacement = DB::transaction(function () use ($cycle, $officer, $data) {
            $new = AlpOfficer::create([
                'alp_program_cycle_id' => $cycle->id,
                'alp_membership_id' => $data['membership_id'],
                'position' => $officer->position,
                'is_president' => $officer->is_president,
                'sort_order' => $officer->sort_order,
                'registrar_status' => 'pending',
                'registrar_remark' => null,
            ]);
            $officer->delete();

            return $new;
        });
        $replacement->load('membership.student');
        $this->workflow->log($cycle, $request->user(), 'officer_replaced', $replacement, [
            'position' => $replacement->position,
            'previous' => $officer->membership?->student?->full_name,
            'officer' => $replacement->membership?->student?->full_name,
        ]);

        return back()->with('success', 'Officer replaced and queued for Registrar certification.');
    }

    public function certifyOfficer(Request $request, AlpProgramCycle $cycle, AlpOfficer $officer)
    {
        abort_unless($request->user()->isSuperAdmin() || $request->user()->hasPermission('alp.registrar-certify'), 403);
        abort_unless($officer->alp_program_cycle_id === $cycle->id, 404);
        $data = $request->validate([
            'remark' => 'nullable|in:'.implode(',', array_keys(AlpOfficer::REMARKS)),
            'status' => 'nullable|in:certified,returned,pending',
            'remarks' => 'nullable|string|max:2000', 'pin' => 'nullable|string',
        ]);
        // The Registrar's remark drives the status: only "Verified—Eligible" certifies.
        $data['status'] = match ($data['remark'] ?? null) {
            'verified_eligible' => 'certified',
            'verified_ineligible' => 'returned',
            'pending_verification' => 'pending',
            default => $data['status'] ?? null,
        };
        abort_if($data['status'] === null, 422, 'Choose a remark for this officer.');
        $this->workflow->verifyPinWhenConfigured($request->user(), $data['pin'] ?? null);
        $membership = $officer->membership;
        $standing = StudentAcademicStanding::where('student_id', $membership->student_id)->where('school_year_id', $cycle->school_year_id)->first();
        $snapshot = $standing ? $standing->only(['gwa', 'subject_count', 'failed_subject_count', 'honors', 'standing', 'processed_at']) : ['standing' => 'No processed academic standing record'];
        $officer->update([
            'registrar_status' => $data['status'], 'registrar_remark' => $data['remark'] ?? ($data['status'] === 'certified' ? 'verified_eligible' : null), 'academic_standing_snapshot' => $snapshot,
            'certified_by' => $data['status'] === 'certified' ? $request->user()->id : null,
            'certified_at' => $data['status'] === 'certified' ? now() : null,
            'certification_remarks' => $data['remarks'] ?? null,
        ]);
        if ($data['status'] === 'certified') {
            $this->workflow->signOfficerCertification($officer, $request->user());
        }
        $this->workflow->log($cycle, $request->user(), 'officer_'.$data['status'], $officer, ['remark' => $data['remark'] ?? null, 'remarks' => $data['remarks'] ?? null]);

        return back()->with('success', 'Officer certification updated.');
    }

    /** One row of a rich row list: formatted cells are sanitized; a risk `level` is a fixed choice, not text. */
    private function cleanRichRow(array $row): array
    {
        $clean = [];
        foreach ($row as $key => $cell) {
            $clean[$key] = $key === 'level'
                ? (in_array($cell, AlpComplianceService::RISK_ROW_LEVELS, true) ? $cell : '')
                : AlpRichText::clean($cell);
        }

        return $clean;
    }

    public function saveDocument(Request $request, AlpProgramCycle $cycle, AlpDocument $document)
    {
        $this->access->authorizeManage($request->user(), $cycle);
        abort_unless($document->alp_program_cycle_id === $cycle->id, 404);
        abort_if(! in_array($cycle->status, ['draft', 'returned'], true), 422, 'Documents are locked while the package is under review.');
        // Formatted-text fields are sanitized to the allow-listed tag set before anything is validated or stored.
        $richFields = AlpComplianceService::RICH_FIELDS[$document->document_type] ?? [];
        $incoming = $request->input('content');
        if (is_array($incoming)) {
            foreach ($richFields as $field) {
                if (! array_key_exists($field, $incoming)) {
                    continue;
                }
                // A row list (e.g. risk mitigations) holds formatted text in each cell.
                $incoming[$field] = is_array($incoming[$field])
                    ? array_map(fn ($row) => is_array($row) ? $this->cleanRichRow($row) : AlpRichText::clean($row), $incoming[$field])
                    : AlpRichText::clean($incoming[$field]);
            }
            $request->merge(['content' => $incoming]);
        }
        // The character cap counts visible text, not markup.
        $limitRules = collect(AlpComplianceService::LETTER_SECTION_FIELDS[$document->document_type] ?? [])
            ->mapWithKeys(fn ($field) => ["content.$field" => ['nullable', 'string', function ($attribute, $value, $fail) {
                if (mb_strlen(AlpRichText::plain($value)) > AlpComplianceService::LETTER_SECTION_MAX_CHARS) {
                    $fail('This section may not be longer than '.AlpComplianceService::LETTER_SECTION_MAX_CHARS.' characters.');
                }
            }]])
            ->all();
        $data = $request->validate(['content' => 'required|array', 'status' => 'required|in:draft,submitted'] + $limitRules);
        $document->update([
            ...$data, 'prepared_by' => $request->user()->id,
            'submitted_at' => $data['status'] === 'submitted' ? now() : null,
        ]);
        $this->workflow->log($cycle, $request->user(), 'document_'.$data['status'], $document);

        return back()->with('success', 'Controlled ALP document saved.');
    }

    public function transition(Request $request, AlpProgramCycle $cycle)
    {
        $data = $request->validate(['action' => 'required|in:submit,review,recommend,approve,return,close,late_recommend', 'remarks' => 'nullable|string|max:3000', 'pin' => 'nullable|string']);
        $action = $data['action'];
        if (in_array($action, ['submit', 'close'], true)) {
            $this->access->authorizeManage($request->user(), $cycle);
        }
        if ($action === 'review') {
            abort_unless($request->user()->isSuperAdmin() || $request->user()->hasAnyPermission(['alp.manage', 'alp.coordinate']) || (int) $cycle->coordinator_id === (int) $request->user()->id, 403);
        }
        if ($action === 'recommend') {
            abort_unless($this->access->isDsaChief($request->user()), 403);
        }
        if ($action === 'approve') {
            abort_unless($this->access->isCampusDirector($request->user()), 403);
        }
        if ($action === 'late_recommend') {
            abort_unless($this->access->actingAction($request->user(), $cycle) === 'late_recommend', 403);
        }
        if ($action === 'return') {
            abort_unless($this->access->canReturn($request->user(), $cycle), 403);
        }
        $this->workflow->transition($cycle, $action, $request->user(), $data['remarks'] ?? null, $data['pin'] ?? null);

        return back()->with('success', 'ALP accreditation workflow updated.');
    }

    public function storeActivity(Request $request, AlpProgramCycle $cycle)
    {
        $this->access->authorizeManage($request->user(), $cycle);
        // Advisers plan their calendar at any point before the year is closed — accreditation is only
        // required to submit an activity for approval.
        abort_if($cycle->status === 'closed', 422, 'This ALP year is closed; activities can no longer be added.');
        $data = $this->validateActivity($request);
        $activity = $cycle->activities()->create([...$data, 'prepared_by' => $request->user()->id]);
        $this->workflow->log($cycle, $request->user(), 'activity_created', $activity);

        return back()->with('success', 'ALP activity plan created.');
    }

    public function updateActivity(Request $request, AlpProgramCycle $cycle, AlpActivity $activity)
    {
        $this->access->authorizeManage($request->user(), $cycle);
        abort_unless($activity->alp_program_cycle_id === $cycle->id, 404);
        abort_if(! in_array($activity->status, ['draft', 'returned'], true), 422, 'Only draft or returned activities can be edited.');
        $activity->update($this->validateActivity($request));
        $this->workflow->log($cycle, $request->user(), 'activity_updated', $activity);

        return back()->with('success', 'ALP activity plan updated.');
    }

    public function destroyActivity(Request $request, AlpProgramCycle $cycle, AlpActivity $activity)
    {
        $this->access->authorizeManage($request->user(), $cycle);
        abort_unless($activity->alp_program_cycle_id === $cycle->id, 404);
        abort_if(! in_array($activity->status, ['draft', 'returned'], true), 422, 'Only draft or returned activities can be deleted.');
        abort_if(AlpReport::where('alp_activity_id', $activity->id)->exists(), 422, 'This activity has a proposal or report on file, so it cannot be deleted.');
        $this->workflow->log($cycle, $request->user(), 'activity_deleted', $activity, ['title' => $activity->title]);
        $activity->delete();

        return back()->with('success', 'Activity removed.');
    }

    /** Submits every complete draft/returned activity in one go (accredited ALPs only). */
    public function submitAllActivities(Request $request, AlpProgramCycle $cycle)
    {
        $this->access->authorizeManage($request->user(), $cycle);
        abort_unless($cycle->status === 'accredited', 422, 'Activities are submitted for approval once the ALP is accredited. Until then they stay in your calendar as drafts.');
        $consentIncomplete = $cycle->memberships()->where('status', 'active')->where('consent_status', '<>', 'received')->exists();
        $submitted = 0;
        $skipped = 0;
        foreach ($cycle->activities()->whereIn('status', ['draft', 'returned'])->get() as $activity) {
            if (! $activity->risk_level || empty($activity->risk_data) || ($activity->consent_required && $consentIncomplete)) {
                $skipped++;

                continue;
            }
            $activity->update(['status' => 'submitted']);
            $this->workflow->log($cycle, $request->user(), 'activity_submit', $activity);
            $submitted++;
        }
        $message = "Submitted {$submitted} activit".($submitted === 1 ? 'y' : 'ies').' for approval.'.($skipped ? " {$skipped} skipped (incomplete risk assessment or parent consent)." : '');

        return back()->with($submitted ? 'success' : 'error', $message);
    }

    public function activityAction(Request $request, AlpProgramCycle $cycle, AlpActivity $activity)
    {
        abort_unless($activity->alp_program_cycle_id === $cycle->id, 404);
        $data = $request->validate(['action' => 'required|in:submit,approve,return,complete', 'remarks' => 'nullable|string|max:3000', 'pin' => 'nullable|string']);
        $action = $data['action'];
        if (in_array($action, ['submit', 'complete'], true)) {
            $this->access->authorizeManage($request->user(), $cycle);
        }
        if (in_array($action, ['approve', 'return'], true)) {
            abort_unless($request->user()->isSuperAdmin() || $request->user()->hasPermission('alp.approve'), 403);
        }

        if ($action === 'submit') {
            abort_unless(in_array($activity->status, ['draft', 'returned'], true), 422);
            abort_unless($cycle->status === 'accredited', 422, 'The ALP must be accredited before an activity can be submitted.');
            abort_if(! $activity->risk_level || empty($activity->risk_data), 422, 'Complete the risk assessment before submitting the activity.');
            if ($activity->consent_required && $cycle->memberships()->where('status', 'active')->where('consent_status', '<>', 'received')->exists()) {
                throw ValidationException::withMessages(['consent' => 'Parent consent is incomplete for one or more active members.']);
            }
            $activity->update(['status' => 'submitted']);
        } elseif ($action === 'approve') {
            abort_unless($activity->status === 'submitted', 422);
            $this->workflow->verifyPinWhenConfigured($request->user(), $data['pin'] ?? null);
            $activity->update(['status' => 'approved', 'approved_by' => $request->user()->id, 'approved_at' => now()]);
            $this->snapshots->recordApproval($activity, 'acid_student_affairs', 1, 'approved', $request->user(), $data['remarks'] ?? '');
            $this->workflow->signActivityApproval($activity, $request->user());
            $this->ams->syncApprovedActivity($activity);
        } elseif ($action === 'return') {
            abort_unless($activity->status === 'submitted', 422);
            abort_if(blank($data['remarks'] ?? null), 422, 'Return remarks are required.');
            $activity->update(['status' => 'returned']);
        } else {
            abort_unless($activity->status === 'approved', 422);
            $forms = app(\App\Services\ALP\AlpActivityFormService::class);
            abort_if($forms->requiresProposal($activity) && ! $forms->proposalApproved($activity), 422, 'The activity proposal (PSHS-00-F-DSA-01) must be approved before the activity can be marked completed.');
            $activity->update(['status' => 'completed', 'completed_at' => now(), 'completion_highlights' => $data['remarks'] ?? $activity->completion_highlights]);
        }
        $this->workflow->log($cycle, $request->user(), 'activity_'.$action, $activity, ['remarks' => $data['remarks'] ?? null]);
        if ($cycle->adviser && $cycle->adviser_id !== $request->user()->id) {
            NotificationService::notifyUser($cycle->adviser, 'ALP Activity', $cycle->program->code, str($activity->status)->title()->toString(), route('alp.cycles.show', $cycle), $data['remarks'] ?? null);
        }

        // Its own condition: the preparer hears the answer even with no adviser, and never about their own decision.
        $preparer = $activity->preparer ?? $cycle->adviser;
        if (in_array($action, ['approve', 'return'], true) && $preparer?->id !== $request->user()->id) {
            \App\Services\Approvals\ApprovalDecisionNotifier::send($preparer, 'ALP Activity', $activity->title, $action === 'approve' ? 'approved' : 'returned', remarks: $data['remarks'] ?? null, url: route('alp.cycles.show', $cycle));
        }

        return back()->with('success', 'ALP activity workflow updated.');
    }

    public function storeFinance(Request $request, AlpProgramCycle $cycle)
    {
        $this->access->authorizeManage($request->user(), $cycle);
        $request->merge(['category' => $request->input('category') ?: null]);
        $data = $request->validate([
            'activity_id' => ['nullable', Rule::exists('alp_activities', 'id')->where('alp_program_cycle_id', $cycle->id)],
            'transaction_date' => 'required|date', 'entry_type' => 'required|in:opening_balance,income,expense,turnover',
            // Controlled buckets the Financial Report (PSHS-00-F-DSA-34) is built from — only
            // required for income/expense, where the form has named sub-sections to total.
            'category' => ['nullable', 'string', 'max:80', Rule::in(match ($request->input('entry_type')) {
                'income' => ['membership_fees', 'income_generating', 'other_sources'],
                'expense' => ['sponsored_activity', 'administrative', 'other'],
                default => [],
            })],
            'description' => 'required|string|max:255', 'amount' => 'required|numeric|min:0|max:999999999.99',
            'source' => 'nullable|string|max:255', 'receipt_base64' => 'nullable|string|max:15000000',
        ]);
        if (! empty($data['receipt_base64'])) {
            $data['receipt_file_id'] = $this->files->uploadDataUri("{$cycle->school_year_id}/{$cycle->id}/finance", $data['receipt_base64']);
        }
        unset($data['receipt_base64']);
        $entry = $cycle->financialEntries()->create([...$data, 'alp_activity_id' => $data['activity_id'] ?? null, 'recorded_by' => $request->user()->id]);
        $this->workflow->log($cycle, $request->user(), 'financial_entry_created', $entry, ['amount' => $entry->amount, 'type' => $entry->entry_type]);

        return back()->with('success', 'Financial entry recorded.');
    }

    public function destroyFinance(Request $request, AlpProgramCycle $cycle, AlpFinancialEntry $entry)
    {
        $this->access->authorizeManage($request->user(), $cycle);
        abort_unless($entry->alp_program_cycle_id === $cycle->id, 404);
        abort_if($entry->status !== 'posted', 422, 'Finalized entries cannot be deleted.');
        $this->files->delete($entry->receipt_file_id);
        $entry->delete();

        return back()->with('success', 'Financial entry removed.');
    }

    private const REPORT_FORM_CODES = [
        'financial' => 'PSHS-00-F-DSA-34', 'accomplishment' => 'PSHS-00-F-DSA-35',
        'attendance_summary' => 'PSHS-00-F-DSA-36', 'coordinator' => 'PSHS-00-F-DSA-37',
    ];

    /** The form as it would be saved, plus what is already saved for this type and period (SWR-2026-0081/0082). */
    public function previewReport(Request $request, AlpProgramCycle $cycle)
    {
        $this->access->authorizeManage($request->user(), $cycle);
        $data = $request->validate([
            'report_type' => 'required|in:accomplishment,attendance_summary,attendance_infractions,financial,coordinator,adviser_evaluation',
            'period' => 'required|string|max:40',
        ]);
        [$from, $to] = app(\App\Services\ALP\AlpReportPeriod::class)->range($cycle->schoolYear, $data['report_type'], $data['period']);
        $signing = app(\App\Services\ALP\AlpReportSigningService::class);
        $existing = AlpReport::where(['alp_program_cycle_id' => $cycle->id] + $data)->first();
        $locked = $existing && $signing->isLocked($existing);

        // A locked report shows what was signed, not what the records say today.
        $figures = $locked ? (array) $existing->data : $this->reportData($cycle, $data['report_type'], $from, $to);
        $code = self::REPORT_FORM_CODES[$data['report_type']] ?? null;

        return response()->json([
            'form_code' => $code ? "{$code}-Ver02-Rev0 05/08/2026" : null,
            'from' => $from, 'to' => $to,
            'activities' => collect($figures['activities'] ?? [])->map(fn ($row) => array_merge($row, [
                'learning_outcomes' => \App\Services\ALP\AlpRichText::plain($row['learning_outcomes'] ?? ''),
                'participants' => \App\Services\ALP\AlpRichText::plain($row['participants'] ?? ''),
            ]))->values(),
            'rows' => array_values($figures['rows'] ?? []),
            'existing' => $existing ? [
                'status' => $existing->status,
                'locked' => $locked,
                'remarks' => (object) collect(data_get($existing->data, 'activities', []))->filter(fn ($r) => isset($r['activity_id']))->pluck('remarks', 'activity_id')->all(),
                'assessment' => data_get($existing->data, 'assessment', []),
                'narrative' => data_get($existing->data, 'narrative', ''),
                'not_applicable' => (bool) data_get($existing->data, 'not_applicable', false),
            ] : null,
        ]);
    }

    public function storeReport(Request $request, AlpProgramCycle $cycle)
    {
        $this->access->authorizeManage($request->user(), $cycle);
        // Assessment cells are formatted text: sanitize first, then cap on visible characters.
        $assessment = $request->input('data.assessment');
        if (is_array($assessment)) {
            $request->merge(['data' => array_merge((array) $request->input('data'), ['assessment' => array_map(
                fn ($row) => is_array($row) ? array_map(fn ($cell) => AlpRichText::clean($cell), $row) : $row,
                $assessment
            )])]);
        }
        $assessmentCap = function ($attribute, $value, $fail) {
            if (mb_strlen(AlpRichText::plain($value)) > 2000) {
                $fail('Each assessment entry may not be longer than 2000 characters.');
            }
        };
        $data = $request->validate([
            'report_type' => 'required|in:accomplishment,attendance_summary,attendance_infractions,financial,coordinator,adviser_evaluation',
            'not_applicable' => 'nullable|boolean',
            'period' => 'required|string|max:40', 'status' => 'required|in:draft,submitted',
            'data' => 'nullable|array',
            'data.assessment' => 'nullable|array',
            'data.assessment.*.strength' => ['nullable', 'string', $assessmentCap],
            'data.assessment.*.weakness' => ['nullable', 'string', $assessmentCap],
            'data.assessment.*.gap' => ['nullable', 'string', $assessmentCap],
            'data.assessment.*.recommendation' => ['nullable', 'string', $assessmentCap],
            'data.narrative' => 'nullable|string|max:5000',
            'data.remarks' => 'nullable|array',
            'data.remarks.*' => ['nullable', \Illuminate\Validation\Rule::in(AlpReport::ACTIVITY_REMARKS)],
            'pin' => 'nullable|string',
        ]);

        $signing = app(\App\Services\ALP\AlpReportSigningService::class);
        $existing = AlpReport::where(['alp_program_cycle_id' => $cycle->id, 'report_type' => $data['report_type'], 'period' => $data['period']])->first();
        if ($existing && $signing->isLocked($existing)) {
            throw \Illuminate\Validation\ValidationException::withMessages(['period' => 'This report is already '.($existing->status === 'approved' ? 'approved' : 'signed by the Coordinator').', so it can no longer be changed.']);
        }

        $periods = app(\App\Services\ALP\AlpReportPeriod::class);
        [$from, $to] = $periods->range($cycle->schoolYear, $data['report_type'], $data['period']);

        $notApplicable = $data['report_type'] === 'financial' && ($data['not_applicable'] ?? false);
        if ($notApplicable && $cycle->financialEntries()->exists()) {
            throw \Illuminate\Validation\ValidationException::withMessages(['not_applicable' => 'This ALP has financial entries, so its financial report cannot be marked Not Applicable.']);
        }

        // Financial/attendance-summary/activities figures are always
        // server-computed from the ledger and roster — never accepted from
        // the client — so a submitted/approved report is an immutable,
        // trustworthy snapshot of what actually happened, matching how the
        // rest of the system treats approval snapshots.
        $reportData = $this->reportData($cycle, $data['report_type'], $from, $to, $data['data'] ?? [])
            + ($notApplicable ? ['not_applicable' => true] : []);
        if ($data['report_type'] === 'accomplishment' && $data['status'] === 'submitted' && collect($reportData['activities'])->contains('remarks', '')) {
            throw \Illuminate\Validation\ValidationException::withMessages(['data.remarks' => 'Choose a remark for every activity before submitting.']);
        }

        // Saved and signed together: a refused PIN or a missing signature image leaves nothing behind.
        [$report, $signed] = \Illuminate\Support\Facades\DB::transaction(function () use ($request, $cycle, $data, $reportData, $signing) {
            $report = AlpReport::updateOrCreate(
                ['alp_program_cycle_id' => $cycle->id, 'report_type' => $data['report_type'], 'period' => $data['period']],
                [
                    'form_code' => self::REPORT_FORM_CODES[$data['report_type']] ?? null,
                    'version_no' => 2, 'revision_no' => 0,
                    'data' => $reportData, 'status' => $data['status'], 'prepared_by' => $request->user()->id,
                    'submitted_at' => $data['status'] === 'submitted' ? now() : null,
                    'reviewed_by' => null, 'approved_at' => null,
                ]
            );
            $this->workflow->log($cycle, $request->user(), 'report_'.$data['status'], $report);
            $signing->settle($report);

            // SWR-2026-0081/0082: Submit is the adviser's signature when they give their PIN or passkey.
            $signed = filled($data['pin'] ?? null)
                && ($signing->nextStage($report->fresh())['stage'] ?? null) === 'adviser'
                && $signing->canSign($report, $request->user());
            if ($signed) {
                $signing->sign($report, $request->user(), $data['pin']);
            }

            return [$report, $signed];
        });

        if (($signing->nextStage($report->fresh())['stage'] ?? null) === 'treasurer') {
            app(\App\Services\StudentSignature\OfficerFormSigningService::class)->notifyTurn($report, 'treasurer');
        } elseif (! $signed) {
            $signing->notifyNext($report, $request->user());
        }

        return back()->with('success', $signed ? 'ALP report signed and submitted.' : 'ALP report saved.');
    }

    public function approveReport(Request $request, AlpProgramCycle $cycle, AlpReport $report)
    {
        $signing = app(\App\Services\ALP\AlpReportSigningService::class);
        if ($signing->hasChain($report)) {
            abort_unless($report->alp_program_cycle_id === $cycle->id, 422);
            $data = $request->validate(['pin' => 'nullable|string', 'remarks' => 'nullable|string|max:2000']);
            $signing->sign($report, $request->user(), $data['pin'] ?? null, $data['remarks'] ?? '');

            return back()->with('success', 'ALP report signed.');
        }

        // Report types without a form (adviser evaluation) keep the single approval.
        abort_unless($request->user()->isSuperAdmin() || $request->user()->hasAnyPermission(['alp.coordinate', 'alp.approve']) || (int) $cycle->coordinator_id === (int) $request->user()->id, 403);
        abort_unless($report->alp_program_cycle_id === $cycle->id && $report->status === 'submitted', 422);
        $data = $request->validate(['pin' => 'nullable|string', 'remarks' => 'nullable|string|max:2000']);
        $this->workflow->verifyPinWhenConfigured($request->user(), $data['pin'] ?? null);
        $report->update(['status' => 'approved', 'reviewed_by' => $request->user()->id, 'approved_at' => now()]);
        $this->snapshots->recordApproval($report, 'alp_report_review', 1, 'approved', $request->user(), $data['remarks'] ?? '');
        $this->workflow->signReportApproval($report, $request->user());

        return back()->with('success', 'ALP report approved.');
    }

    public function file(Request $request, AlpProgramCycle $cycle, string $fileId)
    {
        $this->access->authorizeView($request->user(), $cycle);
        abort_unless(preg_match('/^[A-Za-z0-9_.=-]+$/', $fileId), 404);

        return $this->files->stream($fileId);
    }

    private function validateActivity(Request $request): array
    {
        // The activity form only exposes some optional fields (or none, e.g. budget_amount);
        // Inertia's useForm still submits them as '' rather than omitting them. 'nullable' does
        // not coerce '' to null, so an empty string reaches the DB layer and blows up decimal/time
        // columns with a raw QueryException (500) instead of a validation error. Normalize first.
        $request->merge([
            'start_time' => $request->input('start_time') === '' ? null : $request->input('start_time'),
            'end_time' => $request->input('end_time') === '' ? null : $request->input('end_time'),
            'semester' => $request->input('semester') === '' ? null : $request->input('semester'),
            'budget_amount' => $request->input('budget_amount') === '' ? null : $request->input('budget_amount'),
            'resources_needed' => $request->input('resources_needed') === '' ? null : $request->input('resources_needed'),
        ]);

        $data = $request->validate([
            'title' => 'required|string|max:255', 'activity_type' => 'required|in:regular,major,community_service',
            'start_date' => 'required|date', 'start_time' => 'nullable|date_format:H:i', 'end_date' => 'required|date|after_or_equal:start_date',
            'end_time' => 'nullable|date_format:H:i', 'semester' => 'nullable|in:1st,2nd', 'learning_outcomes' => 'required|string|max:5000',
            'target_participants' => 'required|string|max:2000', 'venue' => 'required|string|max:255', 'is_off_campus' => 'nullable|boolean',
            'budget_amount' => 'nullable|numeric|min:0|max:999999999.99', 'resources_needed' => 'nullable|string|max:5000',
            'risk_level' => 'required|in:low,medium,high', 'risk_data' => 'required|array', 'consent_required' => 'nullable|boolean',
        ]);

        // alp_activities.budget_amount is a NOT NULL decimal column (default 0) — keep it matching
        // the column's own default rather than writing NULL into a non-nullable field.
        $data['budget_amount'] = $data['budget_amount'] ?? 0;

        return $data;
    }

    private function financialSummary(AlpProgramCycle $cycle): array
    {
        $entries = $cycle->financialEntries;
        $opening = (float) $entries->where('entry_type', 'opening_balance')->sum('amount');
        $income = (float) $entries->where('entry_type', 'income')->sum('amount');
        $expenses = (float) $entries->where('entry_type', 'expense')->sum('amount');
        $turnover = (float) $entries->where('entry_type', 'turnover')->sum('amount');

        return compact('opening', 'income', 'expenses', 'turnover') + ['available' => $opening + $income - $expenses - $turnover];
    }

    private function sessionsWithin(AlpProgramCycle $cycle, ?string $from, ?string $to): \Illuminate\Support\Collection
    {
        // The summaries loop over these and every member, so load both up front.
        $cycle->sessions->loadMissing('attendance');
        $cycle->memberships->loadMissing('student');

        return $cycle->sessions->filter(fn ($s) => (! $from || $s->session_date->toDateString() >= $from) && (! $to || $s->session_date->toDateString() <= $to))
            ->sortBy('session_date')->values();
    }

    private function attendanceSummary(AlpProgramCycle $cycle, ?string $from = null, ?string $to = null): array
    {
        $sessions = $this->sessionsWithin($cycle, $from, $to);
        $sessionCount = $sessions->count();
        $attendance = $sessions->flatMap->attendance;

        return $cycle->memberships->map(function ($membership) use ($attendance, $sessionCount) {
            $records = $attendance->where('alp_membership_id', $membership->id);

            return [
                'membership_id' => $membership->id, 'name' => $membership->student?->full_name,
                'sessions' => $sessionCount, 'present' => $records->where('status', 'present')->count(),
                'absent' => $records->where('status', 'absent')->count(), 'tardy' => $records->where('status', 'tardy')->count(),
                'cutting' => $records->where('status', 'cutting')->count(), 'excused' => $records->where('status', 'excused')->count(),
            ];
        })->values()->all();
    }

    /** Members with at least one absence, tardiness or cutting in the period, with the dates. */
    private function attendanceInfractions(AlpProgramCycle $cycle, ?string $from, ?string $to): array
    {
        $sessions = $this->sessionsWithin($cycle, $from, $to);

        return $cycle->memberships->map(function ($membership) use ($sessions) {
            $found = $sessions->map(function ($session) use ($membership) {
                $status = $session->attendance->firstWhere('alp_membership_id', $membership->id)?->status;

                return in_array($status, ['absent', 'tardy', 'cutting'], true) ? ['status' => $status, 'date' => $session->session_date->format('M j')." ({$status})"] : null;
            })->filter()->values();

            return [
                'membership_id' => $membership->id, 'name' => $membership->student?->full_name,
                'absent' => $found->where('status', 'absent')->count(), 'tardy' => $found->where('status', 'tardy')->count(),
                'cutting' => $found->where('status', 'cutting')->count(), 'dates' => $found->pluck('date')->all(),
            ];
        })->filter(fn ($row) => $row['dates'] !== [])->sortBy('name')->values()->all();
    }

    /**
     * PSHS-00-F-DSA-34's three income buckets and three expense buckets,
     * populated straight from AlpFinancialEntry.category (constrained by the
     * Show.vue finance form to exactly these controlled values per
     * entry_type). Each bucket's "Description" is a semicolon-joined list of
     * every entry's own description — the real form has one description
     * line per bucket, not per transaction.
     */
    private function financialReportData(AlpProgramCycle $cycle): array
    {
        $cycle->loadMissing('financialEntries');
        $entries = $cycle->financialEntries;
        $bucket = fn (string $entryType, array $categories) => collect($categories)->mapWithKeys(function ($category) use ($entries, $entryType) {
            $rows = $entries->where('entry_type', $entryType)->where('category', $category);

            return [$category => ['description' => $rows->pluck('description')->filter()->implode('; '), 'amount' => (float) $rows->sum('amount')]];
        })->all();

        $opening = (float) $entries->where('entry_type', 'opening_balance')->sum('amount');
        $income = $bucket('income', ['membership_fees', 'income_generating', 'other_sources']);
        $expenses = $bucket('expense', ['sponsored_activity', 'administrative', 'other']);
        $totalIncome = array_sum(array_column($income, 'amount'));
        $totalExpenses = array_sum(array_column($expenses, 'amount'));

        return [
            'opening_balance' => $opening,
            'income' => $income, 'total_income' => $totalIncome,
            'expenses' => $expenses, 'total_expenses' => $totalExpenses,
            'ending_balance' => $opening + $totalIncome - $totalExpenses,
        ];
    }

    private function reportData(AlpProgramCycle $cycle, string $type, ?string $from, ?string $to, array $input = []): array
    {
        return match ($type) {
            'financial' => $this->financialReportData($cycle),
            'attendance_summary' => ['rows' => $this->attendanceSummary($cycle, $from, $to)],
            'attendance_infractions' => ['rows' => $this->attendanceInfractions($cycle, $from, $to)],
            'accomplishment' => ['activities' => $this->plannedActivities($cycle, $from, $to, $input['remarks'] ?? []), 'assessment' => $input['assessment'] ?? []],
            'coordinator' => $this->activitiesReportData($cycle, $from, $to) + ['assessment' => $input['assessment'] ?? []],
            default => array_intersect_key($input, ['narrative' => true]),
        };
    }

    /**
     * SWR-2026-0082: the Accomplishment Report accounts for everything planned in the period, done or not, so the
     * adviser's remark says what happened to each. Only activities sent back for revision are left out.
     */
    private function plannedActivities(AlpProgramCycle $cycle, ?string $from, ?string $to, array $remarks): array
    {
        return $this->activitiesWithin($cycle, $from, $to)->where('status', '<>', 'returned')
            ->map(fn ($activity) => $this->activityRow($activity) + ['activity_id' => $activity->id, 'remarks' => (string) ($remarks[$activity->id] ?? '')])
            ->values()->all();
    }

    private function activitiesWithin(AlpProgramCycle $cycle, ?string $from, ?string $to)
    {
        $cycle->loadMissing('activities');

        return $cycle->activities
            ->filter(fn ($a) => (! $from || $a->start_date?->toDateString() >= $from) && (! $to || ($a->start_date && $a->start_date->toDateString() <= $to)))
            ->sortBy('start_date');
    }

    private function activityRow($activity): array
    {
        return [
            'date' => $activity->start_date?->format('M j, Y'),
            'title' => $activity->title,
            'learning_outcomes' => $activity->learning_outcomes,
            'participants' => $activity->target_participants,
            'venue' => $activity->venue,
        ];
    }

    /**
     * The "Implemented activities" table of the Coordinator Accomplishment (37)
     * report: completed activities only, Remark/s preferring the activity's own
     * accomplishments note over its completion highlights.
     */
    private function activitiesReportData(AlpProgramCycle $cycle, ?string $from = null, ?string $to = null): array
    {
        return ['activities' => $this->activitiesWithin($cycle, $from, $to)->where('status', 'completed')
            ->map(fn ($activity) => $this->activityRow($activity) + ['remarks' => $activity->accomplishments ?: $activity->completion_highlights])
            ->values()->all()];
    }
}
