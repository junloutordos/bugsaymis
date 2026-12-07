<?php

namespace App\Http\Controllers\ClassRecord;

use App\Http\Controllers\Controller;
use App\Models\ClassRecord\ClassRecord;
use App\Models\ClassRecord\ClassRecordAssessment;
use App\Models\ClassRecord\ClassRecordIlaDate;
use App\Models\ClassRecord\ClassRecordIlaRecord;
use App\Models\ClassRecord\ClassRecordQuarter;
use App\Models\ClassRecord\ClassRecordStudent;
use App\Models\ClassRecord\GradingCategory;
use App\Models\ClassRecord\GradingOption;
use App\Models\FacultyLoading\AcademicTerm;
use App\Models\FacultyLoading\Designation;
use App\Models\FacultyLoading\LoadAssignment;
use App\Models\User;
use App\Services\ClassRecord\ClassRecordIlaPdfService;
use App\Services\ClassRecord\ClassRecordMonitorScopeService;
use App\Services\ClassRecord\WatRuleService;
use App\Services\FacultyLoading\AdvisoryScheduleScopeService;
use App\Services\PerformanceManagement\IPCRWorkflowService;
use App\Services\PersonNameFormatter;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Mpdf\Mpdf;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ClassRecordIlaController extends Controller
{
    public function __construct(
        private readonly ClassRecordMonitorScopeService $monitorScope,
        private readonly ClassRecordIlaPdfService $pdfService,
        private readonly PersonNameFormatter $nameFormatter,
        private readonly AdvisoryScheduleScopeService $advisoryScope,
        private readonly \App\Services\ClassRecord\ClassRecordSignoffService $signoff,
        private readonly \App\Services\ClassRecord\WatLockService $watLock,
        private readonly \App\Services\ClassRecord\IlaMonitoringReportService $reports,
    ) {}

    /** A reviewed (signed) WAT week can't gain, lose or change an ILA date — it would alter what was signed. */
    private function assertWatWeekEditable(ClassRecord $classRecord, string $date): void
    {
        if ($message = $this->watLock->lockedMessageForRecord($classRecord, [$date])) {
            abort(422, $message);
        }
    }

    /** A submitted or approved ILA Monitoring Report freezes the quarter's ILA until a signer returns it (SWR-2026-0073). */
    private function assertReportNotSubmitted(ClassRecord $classRecord, ClassRecordQuarter $quarter): void
    {
        abort_if(
            $this->reports->isLocked($classRecord->id, (int) $quarter->quarter),
            403,
            'The ILA Monitoring Report for this quarter was submitted for signing, so the ILA is locked until a signer returns it.'
        );
    }

    private function isAdmin(): bool
    {
        return Auth::user()->hasPermission('class-records.admin');
    }

    /**
     * Read-only access: admin, the owning teacher, a scoped monitor (CID Chief / AUH), or the
     * grade-wide Homeroom Coordinator of the record's section (not the section's own adviser) (so they can review the ILA Monitoring Report
     * before the teacher submits the quarter). Every write route gates on canEdit(), never this.
     */
    private function canView(ClassRecord $classRecord): bool
    {
        return $classRecord->canView(Auth::user(), 'ila')
            || $this->monitorScope->canView(Auth::user(), $classRecord)
            || $this->advisoryScope->coordinatesSection(Auth::user(), $classRecord->school_year_id, $classRecord->section_id, 'ila', gradeWideOnly: true);
    }

    /** ILA only applies to subjects that reserve an Independent Learning Period. */
    private function assertIlpSubject(ClassRecord $classRecord): void
    {
        abort_unless($classRecord->subject?->has_ilp, 403, "This subject doesn't have an Independent Learning Period — ILA is not applicable.");
    }

    private function resolveQuarter(ClassRecord $classRecord, int $q): ClassRecordQuarter
    {
        abort_unless(in_array($q, [1, 2, 3, 4]), 422, 'Quarter must be 1-4.');

        return ClassRecordQuarter::where('class_record_id', $classRecord->id)
            ->where('quarter', $q)
            ->firstOrFail();
    }

    /**
     * ILA is "assumed complied-with unless marked otherwise": any blank cell
     * on an ungraded date is filled with Compliant before the grid or PDF is
     * read (late roster additions, dates generated into an empty roster,
     * dates from before the default shipped). Never touches a locked quarter
     * or a past school year — historical records stay exactly as they were.
     */
    private function fillDefaultCompliance(ClassRecord $classRecord, ClassRecordQuarter $quarter): void
    {
        if ($quarter->is_locked || ! $classRecord->isCurrentSchoolYear() || $this->reports->isLocked($classRecord->id, (int) $quarter->quarter)) {
            return;
        }

        ClassRecordIlaDate::seedMissingForQuarter($quarter->id);
    }

    // ── GET /class-records/{cr}/quarters/{q}/ila ──────────────────────────────

    public function index(ClassRecord $classRecord, int $q): JsonResponse
    {
        abort_unless($this->canView($classRecord), 403);
        $this->assertIlpSubject($classRecord);

        $quarter = $this->resolveQuarter($classRecord, $q);
        $this->fillDefaultCompliance($classRecord, $quarter);

        $dates = ClassRecordIlaDate::where('class_record_quarter_id', $quarter->id)
            ->orderBy('date')
            ->get(['id', 'date', 'is_auto_generated', 'sort_order', 'title', 'is_graded', 'class_record_assessment_id']);

        $records = ClassRecordIlaRecord::whereHas('ilaDate', fn ($sq) => $sq->where('class_record_quarter_id', $quarter->id)
        )
            ->get(['class_record_ila_date_id', 'class_record_student_id', 'status'])
            ->mapWithKeys(fn ($r) => [
            "{$r->class_record_student_id}_{$r->class_record_ila_date_id}" => $r->status,
        ]);

        return response()->json([
            'dates' => $dates,
            'records' => $records,
            'workflow' => $this->reports->workflowFor($classRecord, $q, Auth::user()),
        ]);
    }

    // ── GET /class-records/{cr}/quarters/{q}/ila/pdf ──────────────────────────

    /**
     * Streams the Independent Learning Activities Monitoring Report as a
     * server-rendered PDF (mPDF), A4 landscape — same header/footer banner
     * images and 4-column signatories layout as the WAT print export
     * (Prepared/Monitored/Reviewed/Approved), for a consistent "official
     * form" look across Class Record exports.
     *
     * Gated by canView() (owning teacher / admin / scoped monitor), same as
     * index() — unlike WAT's printForm(), which restricts printing to
     * Coordinator/ACIDAA/admin because that form consolidates a whole
     * section across every subject. This PDF is scoped to one subject's own
     * class record, and its "Prepared by" signatory IS the owning teacher,
     * so there's no separate print-vs-view privilege to gate on here.
     */
    public function printPdf(ClassRecord $classRecord, int $q): StreamedResponse
    {
        abort_unless($this->canView($classRecord) || $this->reports->canViewReport(Auth::user(), $classRecord, $q), 403);
        $this->assertIlpSubject($classRecord);

        $quarter = $this->resolveQuarter($classRecord, $q);
        $this->fillDefaultCompliance($classRecord, $quarter);
        $classRecord->loadMissing('teacher:id,name');

        // A submitted report prints exactly what was signed (its frozen snapshot), with the signatures on it.
        $report = $this->reports->find($classRecord->id, (int) $quarter->quarter);
        $frozen = $report?->isLocked() && $report->snapshot;
        $data = $frozen ? $this->reports->printDataFromSnapshot($report->snapshot) : $this->pdfService->buildPrintData($quarter);

        $acidaaUserId = $this->acidaaAssignmentQuery($classRecord->school_year_id)
            ->latest('id')->value('user_id');
        $cidChief = $this->signoff->cidChiefFor($classRecord);

        // Scoped to the class record's OWN school year (not "current") so
        // printing a past quarter still shows whoever was HR Coordinator
        // then — same reasoning acidaaAssignmentQuery() already applies
        // above. Grade-wide coordinator wins over a per-section adviser,
        // same rule the WAT print signatory ("Consolidated by" /
        // "Homeroom Coordinator") already uses via this same service.
        $term = AcademicTerm::where('school_year_id', $classRecord->school_year_id)
            ->where('is_current', true)->first();
        $coordinatorUserId = $term
            ? $this->advisoryScope->adviserUserIdsBySection($term->id, [$classRecord->section_id])->get($classRecord->section_id)
            : null;

        $signatures = $frozen ? $this->reports->signaturesFor($report) : [];
        $designated = $frozen ? ($report->snapshot['signatories'] ?? []) : [];

        return $this->renderPdf($classRecord, $quarter, $data, [
            'preparedName' => $signatures['prepared']['name'] ?? $designated['prepared'] ?? ($classRecord->teacher ? $this->nameFormatter->formal($classRecord->teacher) : null),
            'coordinatorName' => $signatures['coordinator']['name'] ?? $designated['coordinator'] ?? ($coordinatorUserId ? $this->nameFormatter->formal(User::findOrFail($coordinatorUserId)) : null),
            'acidaaName' => $signatures['acidaa']['name'] ?? $designated['acidaa'] ?? ($acidaaUserId ? $this->nameFormatter->formal(User::findOrFail($acidaaUserId)) : null),
            'cidChiefName' => $signatures['cid']['name'] ?? $designated['cid'] ?? ($cidChief ? $this->nameFormatter->formal($cidChief) : null),
            'signatures' => $signatures,
        ]);
    }

    /**
     * Builds and streams the ILA Summary PDF. A4 landscape, full-bleed
     * repeating header/footer banner images sized from their own aspect
     * ratio (same approach as WeeklyAssessmentTrackerController::renderPdf).
     * The footer additionally carries a small "Generated on / Page X of Y"
     * line via mPDF's {PAGENO}/{nbpg} footer variables — these only resolve
     * inside SetHTMLFooter content, not the page body, so they can't be
     * written directly into the Blade view.
     */
    private function renderPdf(ClassRecord $classRecord, ClassRecordQuarter $quarter, array $data, array $extra): StreamedResponse
    {
        $headerPath = public_path('images/report_header_landscape.jpg');
        $footerPath = public_path('images/report_footer_landscape.jpg');

        $hInfo = @getimagesize($headerPath);
        $fInfo = @getimagesize($footerPath);
        $headerMm = $hInfo ? round(($hInfo[1] / $hInfo[0]) * 297) + 3 : 28;
        $footerMm = ($fInfo ? round(($fInfo[1] / $fInfo[0]) * 297) + 3 : 28) + 4;

        $qLabel = ClassRecordIlaPdfService::QUARTER_LABELS[$quarter->quarter];
        $generatedAt = now()->timezone('Asia/Manila')->format('F j, Y g:i A');

        $html = view('class-record.ila-pdf', array_merge([
            'classRecord' => $classRecord,
            'qLabel' => $qLabel,
        ], $data, $extra))->render();

        \App\Support\MemoryLimit::atLeast('256M');

        $title = "ILA Summary — {$classRecord->subject_name} — {$classRecord->year_level_section} — {$qLabel} Quarter";

        // One page, always: the layout is shrunk (spacing first, fonts gently, floor 4.8pt) until it fits.
        $makeMpdf = function () use ($headerMm, $footerMm, $headerPath, $footerPath, $generatedAt, $title): Mpdf {
            $mpdf = new Mpdf([
                'mode' => 'utf-8',
                'format' => 'A4',
                'orientation' => 'L',
                'margin_left' => 0,
                'margin_right' => 0,
                'margin_top' => $headerMm,
                'margin_bottom' => $footerMm,
                'margin_header' => 0,
                'margin_footer' => 0,
                'tempDir' => sys_get_temp_dir(),
            ]);

            $mpdf->SetHTMLHeader('<img src="'.$headerPath.'" style="width:100%; display:block;">');
            $mpdf->SetHTMLFooter(
                '<div style="width:100%;">'
                .'<img src="'.$footerPath.'" style="width:100%; display:block;">'
                .'<div style="text-align:right; font-size:6.5pt; color:#94a3b8; padding:1mm 10mm 0;">'
                .'Generated on '.$generatedAt.' &middot; Page {PAGENO} of {nbpg}'
                .'</div></div>'
            );
            $mpdf->SetTitle($title);

            return $mpdf;
        };

        $pdfBytes = \App\Support\OnePageFitter::render($makeMpdf, $html, null, "ILA class record {$classRecord->id} Q{$quarter->quarter}");
        $subject = preg_replace('/[^A-Za-z0-9_-]/', '_', $classRecord->subject_name);
        $section = preg_replace('/[^A-Za-z0-9_-]/', '_', $classRecord->year_level_section);
        $filename = "ILA_Summary_{$subject}_{$section}_Q{$quarter->quarter}.pdf";

        return new StreamedResponse(function () use ($pdfBytes) {
            echo $pdfBytes;
        }, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$filename.'"',
            'Content-Length' => strlen($pdfBytes),
        ]);
    }

    private function acidaaAssignmentQuery(int $schoolYearId)
    {
        $designationIds = Designation::whereIn('code', IPCRWorkflowService::ACIDAA_DESIGNATION_CODES)
            ->orWhere('name', 'like', 'Assistant CID Chief for Academic Affairs%')
            ->pluck('id');

        return LoadAssignment::whereIn('designation_id', $designationIds)
            ->where('school_year_id', $schoolYearId);
    }

    // ── POST /class-records/{cr}/quarters/{q}/ila/dates ───────────────────────

    public function storeDate(Request $request, ClassRecord $classRecord, int $q): JsonResponse
    {
        abort_unless($classRecord->canEdit(Auth::user(), null, 'ila'), 403);
        $this->assertIlpSubject($classRecord);
        abort_if(! $classRecord->isCurrentSchoolYear(), 403, 'This class record is from a past school year and is read-only.');

        $quarter = $this->resolveQuarter($classRecord, $q);
        abort_if($quarter->is_locked, 403, 'Quarter is locked.');
        $this->assertReportNotSubmitted($classRecord, $quarter);

        $validated = $request->validate([
            'date' => 'required|date',
        ]);
        $this->assertWatWeekEditable($classRecord, $validated['date']);

        $maxOrder = ClassRecordIlaDate::where('class_record_quarter_id', $quarter->id)
            ->max('sort_order') ?? 0;

        // Explicitly re-adding a date the teacher (or cron-suppression) removed
        // lifts its tombstone. A manually added date defaults to Compliant for
        // every active student, same as a cron-generated one.
        DB::table('class_record_ila_removed_dates')
            ->where('class_record_quarter_id', $quarter->id)
            ->where('date', $validated['date'])
            ->delete();

        $date = ClassRecordIlaDate::firstOrCreate(
            ['class_record_quarter_id' => $quarter->id, 'date' => $validated['date']],
            ['sort_order' => $maxOrder + 1, 'is_auto_generated' => false]
        );
        $date->seedDefaultCompliance();

        return response()->json($date);
    }

    // ── DELETE /class-records/{cr}/quarters/{q}/ila/dates/{ilaDate} ───────────

    public function destroyDate(ClassRecord $classRecord, int $q, ClassRecordIlaDate $ilaDate): JsonResponse
    {
        abort_unless($classRecord->canEdit(Auth::user(), null, 'ila'), 403);
        $this->assertIlpSubject($classRecord);
        abort_if(! $classRecord->isCurrentSchoolYear(), 403, 'This class record is from a past school year and is read-only.');

        $quarter = $this->resolveQuarter($classRecord, $q);
        abort_unless($ilaDate->class_record_quarter_id === $quarter->id, 404);
        abort_if($quarter->is_locked, 403, 'Quarter is locked.');
        $this->assertReportNotSubmitted($classRecord, $quarter);
        abort_if($ilaDate->is_graded, 422, 'This ILA date is graded — revert it to non-graded before removing it.');
        $this->assertWatWeekEditable($classRecord, $ilaDate->date->toDateString());

        DB::transaction(function () use ($ilaDate, $quarter) {
            if ($ilaDate->is_auto_generated) {
                DB::table('class_record_ila_removed_dates')->insertOrIgnore([
                    'class_record_quarter_id' => $quarter->id,
                    'date' => $ilaDate->date->toDateString(),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
            $ilaDate->delete();
        });

        return response()->json(['message' => 'Date removed.']);
    }

    // ── PATCH /class-records/{cr}/quarters/{q}/ila/dates/{ilaDate}/title ─────

    /**
     * Sets/edits the activity name for a not-yet-graded ILA date — purely
     * descriptive, shown in the WAT print's Assessment column in place of
     * the generic "Independent Learning Activity" placeholder. Once graded,
     * the real title lives on the linked class_record_assessments row
     * instead (set at grading time), so this is blocked for graded dates.
     */
    public function updateTitle(Request $request, ClassRecord $classRecord, int $q, ClassRecordIlaDate $ilaDate): JsonResponse
    {
        abort_unless($classRecord->canEdit(Auth::user(), null, 'ila'), 403);
        $this->assertIlpSubject($classRecord);
        abort_if(! $classRecord->isCurrentSchoolYear(), 403, 'This class record is from a past school year and is read-only.');

        $quarter = $this->resolveQuarter($classRecord, $q);
        abort_unless($ilaDate->class_record_quarter_id === $quarter->id, 404);
        abort_if($quarter->is_locked, 403, 'Quarter is locked.');
        $this->assertReportNotSubmitted($classRecord, $quarter);
        abort_if($ilaDate->is_graded, 422, 'This ILA date is already graded — its title is set from the graded assessment instead.');
        $this->assertWatWeekEditable($classRecord, $ilaDate->date->toDateString());

        $validated = $request->validate([
            'title' => 'nullable|string|max:255',
        ]);

        $ilaDate->update(['title' => $validated['title'] ?: null]);

        return response()->json($ilaDate->fresh());
    }

    // ── POST /class-records/{cr}/quarters/{q}/ila/records ─────────────────────

    public function upsert(Request $request, ClassRecord $classRecord, int $q): JsonResponse
    {
        abort_unless($classRecord->canEdit(Auth::user(), null, 'ila'), 403);
        $this->assertIlpSubject($classRecord);
        abort_if(! $classRecord->isCurrentSchoolYear(), 403, 'This class record is from a past school year and is read-only.');

        $quarter = $this->resolveQuarter($classRecord, $q);
        abort_if($quarter->is_locked, 403, 'Quarter is locked.');
        $this->assertReportNotSubmitted($classRecord, $quarter);

        $validated = $request->validate([
            'records' => 'required|array|min:1',
            'records.*.date_id' => 'required|integer|exists:class_record_ila_dates,id',
            'records.*.student_id' => 'required|integer|exists:class_record_students,id',
            'records.*.status' => 'nullable|in:compliant,non_compliant',
        ]);

        // "exists" only proves the IDs are valid rows *somewhere* — without this,
        // a teacher could pass a date_id/student_id belonging to another class
        // record entirely and delete or overwrite someone else's ILA data.
        $dateIds = collect($validated['records'])->pluck('date_id')->unique();
        $validDateIds = ClassRecordIlaDate::whereIn('id', $dateIds)
            ->where('class_record_quarter_id', $quarter->id)
            ->pluck('id');
        abort_if($validDateIds->count() !== $dateIds->count(), 422, 'One or more dates do not belong to this quarter.');

        $studentIds = collect($validated['records'])->pluck('student_id')->unique();
        $validStudentIds = ClassRecordStudent::whereIn('id', $studentIds)
            ->where('class_record_quarter_id', $quarter->id)
            ->pluck('id');
        abort_if($validStudentIds->count() !== $studentIds->count(), 422, 'One or more students do not belong to this class record.');

        $now = now();
        $toUpsert = [];

        foreach ($validated['records'] as $item) {
            $status = $item['status'] ?? null;

            if ($status === null) {
                DB::table('class_record_ila_records')
                    ->where('class_record_ila_date_id', $item['date_id'])
                    ->where('class_record_student_id', $item['student_id'])
                    ->delete();
            } else {
                $toUpsert[] = [
                    'class_record_ila_date_id' => $item['date_id'],
                    'class_record_student_id' => $item['student_id'],
                    'status' => $status,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }

        if ($toUpsert) {
            DB::table('class_record_ila_records')->upsert(
                $toUpsert,
                ['class_record_ila_date_id', 'class_record_student_id'],
                ['status', 'updated_at']
            );
        }

        return response()->json(['message' => count($toUpsert).' record(s) saved.']);
    }

    // ── POST /class-records/{cr}/quarters/{q}/ila/dates/{ilaDate}/grade ───────

    /**
     * Elects a specific ILA date for grading — the same decision as plotting
     * any other WAT assessment, gated by the same rules: locked in no later
     * than 12:00 NN the Wednesday before its week (WatRuleService), and counted
     * against the section's daily/weekly graded & major caps. The date's
     * existing compliance marks seed the initial scores (compliant = full
     * credit, non-compliant = 0) so nothing already recorded is lost; the
     * teacher can still adjust individual scores afterward via the normal
     * WAT score entry.
     */
    public function gradeDate(Request $request, ClassRecord $classRecord, int $q, ClassRecordIlaDate $ilaDate): JsonResponse
    {
        abort_unless($classRecord->canEdit(Auth::user(), null, 'ila'), 403);
        $this->assertIlpSubject($classRecord);
        abort_if(! $classRecord->isCurrentSchoolYear(), 403, 'This class record is from a past school year and is read-only.');

        $quarter = $this->resolveQuarter($classRecord, $q);
        abort_unless($ilaDate->class_record_quarter_id === $quarter->id, 404);
        abort_if($quarter->is_locked, 403, 'Quarter is locked.');
        $this->assertReportNotSubmitted($classRecord, $quarter);
        abort_if($ilaDate->is_graded, 422, 'This ILA date is already graded.');

        $isAdmin = $this->isAdmin();
        $date = $ilaDate->date->toDateString();
        $this->assertWatWeekEditable($classRecord, $date);

        if (! $isAdmin && $this->watLock->plottingDeadlineViolated($classRecord->section_id, $classRecord->school_year_id, $date)) {
            $deadline = WatRuleService::plottingDeadline($date)->format('D, M d, Y \a\t 12:00 NN');
            abort(422, "Too late to grade this ILA date — the plotting deadline for its week was {$deadline}. The decision to grade an ILA session must be made no later than 12:00 NN of the Wednesday before its week, same as any other assessment.");
        }

        $validated = $request->validate([
            'grading_category_id' => 'required|integer|exists:grading_categories,id',
            'title' => 'required|string|max:255',
            'max_score' => 'required|numeric|min:0.01',
        ]);

        $category = GradingCategory::findOrFail($validated['grading_category_id']);
        $optionId = $quarter->grading_option_id ?? $classRecord->grading_option_id;
        $option = GradingOption::with('categories')->find($optionId);
        $leafIds = $option ? $option->leafCategories()->pluck('id')->map(fn ($id) => (int) $id)->all() : [];
        abort_unless(in_array($category->id, $leafIds, true), 422, "That category is not part of this quarter's grading option.");

        $grade = $classRecord->section?->levelid;
        abort_if($grade === null, 422, 'This class record has no section linked.');

        // Computed here (not just below, where it's needed again for the
        // actual row) so isMajor() can divide by the true post-insert count
        // for this category — ILA dates accumulate daily and can exceed the
        // category's configured max_assessments cap just like any other
        // assessment type.
        $nextNumber = 1 + (int) ClassRecordAssessment::where('class_record_quarter_id', $quarter->id)
            ->where('grading_category_id', $category->id)
            ->max('assessment_number');

        $assessmentType = WatRuleService::deriveType($category->code, 1);
        $isMajor = WatRuleService::isMajor($assessmentType, $category, $nextNumber);

        // Daily/weekly caps — pooled with Science Core/Elective synthetic
        // sections, same rule as any other plotted assessment. ILA dates are
        // only ever generated on days the schedule already meets, so the
        // schedule-day check (WatRuleService::meetsOnDate) is redundant here.
        $candidate = [[
            'assessment_key' => 'ila:'.$ilaDate->id,
            'activity_date' => $date,
            'section_id' => $classRecord->section_id,
            'subject_id' => $classRecord->subject_id,
            'subject_type' => $classRecord->subject?->subject_type,
            // Compliance-mode categories (e.g. Values Education) never count
            // toward the graded cap — see WatRuleService::countsTowardGradedCap().
            'is_graded' => WatRuleService::countsTowardGradedCap($category),
            'is_major' => $isMajor,
        ]];
        $dayCounts = WatRuleService::gradeCountsOnDate(
            $classRecord->section_id,
            $grade,
            $classRecord->school_year_id,
            $date,
            [],
            $candidate
        );
        if ($dayCounts['graded'] > WatRuleService::DAILY_GRADED_MAX) {
            abort(422, 'This section would have '.$dayCounts['graded']." graded assessments on {$date} — the WAT limit is ".WatRuleService::DAILY_GRADED_MAX.' graded assessments per day.');
        }
        if ($isMajor && $dayCounts['major'] > WatRuleService::DAILY_MAJOR_MAX) {
            abort(422, 'This section would have '.$dayCounts['major']." major assessments on {$date} — the WAT limit is ".WatRuleService::DAILY_MAJOR_MAX.' major assessments per day.');
        }

        $weekStart = Carbon::parse($date)->startOfWeek(Carbon::MONDAY)->toDateString();
        $weekCounts = WatRuleService::gradeCountsInWeek(
            $classRecord->section_id,
            $grade,
            $classRecord->school_year_id,
            $weekStart,
            [],
            $candidate
        );
        if ($weekCounts['graded'] > WatRuleService::WEEKLY_GRADED_MAX) {
            abort(422, 'This section would have '.$weekCounts['graded']." graded assessments in the week of {$weekStart} — the WAT limit is ".WatRuleService::WEEKLY_GRADED_MAX.' graded assessments per week.');
        }
        if ($isMajor && $weekCounts['major'] > WatRuleService::WEEKLY_MAJOR_MAX) {
            abort(422, 'This section would have '.$weekCounts['major']." major assessments in the week of {$weekStart} — the WAT limit is ".WatRuleService::WEEKLY_MAJOR_MAX.' major assessments per week.');
        }

        $nextSort = 1 + (int) ClassRecordAssessment::where('class_record_quarter_id', $quarter->id)->max('sort_order');

        $assessment = null;
        DB::transaction(function () use (&$assessment, $quarter, $category, $assessmentType, $isMajor, $nextNumber, $nextSort, $validated, $date, $ilaDate) {
            $assessment = ClassRecordAssessment::create([
                'class_record_quarter_id' => $quarter->id,
                'grading_category_id' => $category->id,
                'assessment_type' => $assessmentType,
                'is_graded' => true,
                'is_major' => $isMajor,
                'assessment_number' => $nextNumber,
                'title' => $validated['title'],
                'activity_date' => $date,
                'plotted_at' => now(),
                'max_score' => $validated['max_score'],
                'sort_order' => $nextSort,
            ]);

            // Score every currently active student, not just those with an
            // existing ILA record — a student with no record at all (e.g.
            // enrolled after this date was created, before seedDefaultCompliance()
            // could cover them) now defaults to compliant/full credit too,
            // consistent with ILA's "assumed complied-with unless marked
            // otherwise" default (see ClassRecordIlaDate::seedDefaultCompliance()).
            // Scoped to is_active — a student deactivated/dropped between being
            // marked and this date being graded gets no score row, same as
            // ClassRecordQuarter::students() excluding them everywhere else.
            $activeStudentIds = ClassRecordStudent::where('class_record_quarter_id', $quarter->id)
                ->where('is_active', true)
                ->pluck('id');
            $statusByStudent = ClassRecordIlaRecord::where('class_record_ila_date_id', $ilaDate->id)
                ->pluck('status', 'class_record_student_id');

            $now = now();
            $scoreRows = $activeStudentIds->map(fn ($studentId) => [
                'class_record_student_id' => $studentId,
                'class_record_assessment_id' => $assessment->id,
                'score' => ($statusByStudent->get($studentId) ?? 'compliant') === 'compliant' ? $validated['max_score'] : 0,
                'created_at' => $now,
                'updated_at' => $now,
            ])->values()->all();

            if ($scoreRows) {
                DB::table('class_record_scores')->insert($scoreRows);
            }

            $ilaDate->update([
                'is_graded' => true,
                'class_record_assessment_id' => $assessment->id,
                'graded_by_id' => Auth::id(),
                'graded_decided_at' => now(),
            ]);
        });

        return response()->json(['ilaDate' => $ilaDate->fresh(), 'assessment' => $assessment]);
    }

    // ── DELETE /class-records/{cr}/quarters/{q}/ila/dates/{ilaDate}/grade ─────

    /**
     * Reverts an ILA date back to compliance-only — only while its plotting
     * window is still open (same deadline as grading it in the first place).
     * Once the Wednesday-noon deadline passes, the decision is locked, same as
     * any other WAT assessment.
     */
    public function ungradeDate(ClassRecord $classRecord, int $q, ClassRecordIlaDate $ilaDate): JsonResponse
    {
        abort_unless($classRecord->canEdit(Auth::user(), null, 'ila'), 403);
        $this->assertIlpSubject($classRecord);
        abort_if(! $classRecord->isCurrentSchoolYear(), 403, 'This class record is from a past school year and is read-only.');

        $quarter = $this->resolveQuarter($classRecord, $q);
        abort_unless($ilaDate->class_record_quarter_id === $quarter->id, 404);
        abort_if($quarter->is_locked, 403, 'Quarter is locked.');
        $this->assertReportNotSubmitted($classRecord, $quarter);
        abort_unless($ilaDate->is_graded, 422, 'This ILA date is not graded.');

        $this->assertWatWeekEditable($classRecord, $ilaDate->date->toDateString());

        if (! $this->isAdmin() && $this->watLock->plottingDeadlineViolated($classRecord->section_id, $classRecord->school_year_id, $ilaDate->date->toDateString())) {
            abort(422, 'Too late to un-grade this ILA date — the plotting deadline for its week has passed.');
        }

        DB::transaction(function () use ($ilaDate) {
            $assessmentId = $ilaDate->class_record_assessment_id;
            $ilaDate->update([
                'is_graded' => false,
                'class_record_assessment_id' => null,
                'graded_by_id' => null,
                'graded_decided_at' => null,
            ]);
            if ($assessmentId) {
                ClassRecordAssessment::whereKey($assessmentId)->delete(); // cascades to class_record_scores
            }
        });

        return response()->json(['message' => 'ILA date reverted to non-graded.']);
    }
}
