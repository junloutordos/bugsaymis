<?php

namespace App\Http\Controllers\ClassRecord;

use App\Http\Controllers\Controller;
use App\Models\ClassRecord\ClassRecord;
use App\Models\ClassRecord\QuarterExamWindow;
use App\Models\ClassRecord\SchoolYearQuarter;
use App\Models\ClassRecord\WatReview;
use App\Models\FacultyLoading\AcademicTerm;
use App\Models\FacultyLoading\Designation;
use App\Models\FacultyLoading\LoadAssignment;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\FacultyLoading\Section;
use App\Models\User;
use App\Services\ClassRecord\WatPdfPaginator;
use App\Services\ClassRecord\WatRuleService;
use App\Services\FacultyLoading\AdvisoryScheduleScopeService;
use App\Services\PerformanceManagement\IPCRWorkflowService;
use App\Services\PersonNameFormatter;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Mpdf\Mpdf;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Weekly Assessment Tracker (WAT) pages.
 *
 * - Homeroom Coordinators consolidate and print the WAT for their assigned
 *   section(s)/grade range. Coordinator scope is resolved through
 *   AdvisoryScheduleScopeService from the Designations module (HR_ADV /
 *   HR_ACAD categories) — NOT the legacy Section::adviser column, and NOT
 *   tied to holding a teaching load.
 * - Subject teachers may VIEW the WAT (read-only) for sections where they
 *   hold a 'teaching' LoadAssignment, but may NOT print the form or review
 *   other sections — those actions remain Coordinator/ACIDAA/admin-only.
 * - The ACIDAA (resolved through the Faculty Loading designation, same as
 *   the IPCR chain) and class-records.admin review section-weeks campus-wide.
 */
class WeeklyAssessmentTrackerController extends Controller
{
    public function __construct(
        private AdvisoryScheduleScopeService $advisoryScope,
        private PersonNameFormatter $nameFormatter,
        private \App\Services\ClassRecord\ClassRecordSignoffService $signoff,
        private \App\Services\ClassRecord\WatReviewService $watReviews,
        private \App\Services\DigitalSignatureService $signatures,
    ) {}

    // ── GET /class-records/wat ────────────────────────────────────────────────

    public function index(Request $request)
    {
        $user = Auth::user();
        $sy = $this->currentSchoolYear();
        $term = $this->currentAcademicTerm($sy);

        $canReview = $this->canReview($user, $sy->id);
        $isCoordinator = $this->advisoryScope->sectionIds($user, $term->id, 'wat') !== [];
        $isTeacher = $this->teachingSectionIds($user, $sy->id) !== [];
        abort_unless($isCoordinator || $canReview || $isTeacher, 403);

        $sections = $this->accessibleSections($user, $sy->id, $term->id, $canReview, $isCoordinator);
        abort_if($sections->isEmpty(), 403, 'You have no sections to track — WAT is available to Homeroom Coordinators (via Designations) and to subject teachers for the sections they teach.');

        $weekStart = Carbon::parse($request->query('week', now()->toDateString()))
            ->startOfWeek(Carbon::MONDAY)->toDateString();

        $sectionId = (int) $request->query('section', $sections->first()['id'] ?? 0);
        abort_unless(! $sectionId || $sections->pluck('id')->contains($sectionId), 403, 'You do not have access to that section.');

        $isAdmin = $user->hasPermission('class-records.admin');

        return Inertia::render('ClassRecord/Wat/Index', [
            'sections' => $sections->values(),
            'sectionId' => $sectionId ?: null,
            'weekStart' => $weekStart,
            'wat' => $sectionId ? WatRuleService::weekData($sectionId, $sy->id, $weekStart) : null,
            'canReview' => $canReview,
            'isCoordinator' => $isCoordinator,
            'workflow' => $sectionId ? $this->workflow($user, $sectionId, $sy, $term, $weekStart, $sections) : null,
            'ilaReports' => $isCoordinator && $sectionId ? $this->ilaReports($sectionId, $sy->id) : [],
            'schoolYear' => $sy->only(['id', 'name']),
            'canManageExamWindows' => $isAdmin,
            'examWindows' => $isAdmin
                ? QuarterExamWindow::where('school_year_id', $sy->id)->orderBy('quarter')->get()
                : [],
            'quarterCalendar' => $isAdmin
                ? SchoolYearQuarter::where('school_year_id', $sy->id)->orderBy('quarter')->get()
                : [],
        ]);
    }

    /**
     * ILA Monitoring Report entry points for the Homeroom Coordinator: one row per ILP-subject class
     * record in the section, with each quarter's submission state, so the coordinator can open the
     * (read-only) report and review it before the teacher submits the quarter.
     */
    private function ilaReports(int $sectionId, int $schoolYearId): array
    {
        $records = ClassRecord::with(['subject:id,name,has_ilp', 'teacher:id,name', 'quarters:id,class_record_id,quarter'])
            ->where('school_year_id', $schoolYearId)
            ->where('section_id', $sectionId)
            ->where('status', '<>', 'archived')
            ->get()
            ->filter(fn ($r) => $r->subject?->has_ilp)
            ->values();

        $states = app(\App\Services\ClassRecord\QuarterApprovalService::class)->stateMap($records);

        return $records->map(fn ($r) => [
            'class_record_id' => $r->id,
            'subject_name' => $r->subject_name,
            'category_label' => $r->category_label,
            'teacher_name' => $r->teacher?->name,
            'quarters' => $r->quarters->sortBy('quarter')->map(fn ($q) => [
                'quarter' => (int) $q->quarter,
                'state' => $states[$r->id][$q->quarter] ?? 'draft',
                'pdf_url' => route('class-records.ila.pdf', ['classRecord' => $r->id, 'q' => $q->quarter]),
            ])->values()->all(),
        ])->all();
    }

    // ── GET /class-records/wat/my-tracker ─────────────────────────────────────

    /**
     * Individual Faculty WAT Tracker — a teacher's own plotted assessments
     * across every class record they own this school year (any section,
     * any subject), for one Mon–Fri week. Open to any authenticated user
     * with at least one class record this SY (teacher_id or PEHM co-teacher);
     * unlike index()/review(), this carries no coordinator/ACIDAA gate since
     * it only ever surfaces the caller's own data.
     */
    public function myTracker(Request $request)
    {
        $user = Auth::user();
        $sy = $this->currentSchoolYear();

        $weekStart = Carbon::parse($request->query('week', now()->toDateString()))
            ->startOfWeek(Carbon::MONDAY)->toDateString();

        // A delegate may open the tracker of a teacher they currently cover (Access Control → Delegations).
        $covered = $user->coveredUserIds('wat');
        $teacherId = (int) $request->query('teacher', $user->id);
        abort_unless($teacherId === (int) $user->id || in_array($teacherId, $covered, true), 403, 'You do not cover that teacher.');

        $hasRecords = ClassRecord::where('school_year_id', $sy->id)
            ->where('status', '<>', 'archived')
            ->where(fn ($q) => $q->where('teacher_id', $teacherId)
                ->orWhereHas('coTeachers', fn ($ct) => $ct->where('user_id', $teacherId)))
            ->exists();

        return Inertia::render('ClassRecord/Wat/MyTracker', [
            'weekStart' => $weekStart,
            'tracker' => $hasRecords ? WatRuleService::facultyWeekData($teacherId, $sy->id, $weekStart) : null,
            'schoolYear' => $sy->only(['id', 'name']),
            'reschedules' => \App\Models\ClassRecord\WatReschedule::with(['assessment:id,title', 'classRecord:id,subject_name,category_label', 'requestedBy:id,name', 'decidedBy:id,name'])
                ->where('school_year_id', $sy->id)->where('requested_by_id', $teacherId)
                ->where(fn ($q) => $q->where('from_week', $weekStart)->orWhere('to_week', $weekStart))
                ->where('status', '<>', \App\Models\ClassRecord\WatReschedule::STATUS_CANCELLED)
                ->orderByDesc('id')->get()
                ->map(fn ($r) => \App\Services\ClassRecord\WatRescheduleService::present($r) + ['assessment_id' => (int) $r->class_record_assessment_id])
                ->values()->all(),
            'rescheduleReasons' => \App\Models\ClassRecord\WatReschedule::REASONS,
            'teacherId' => $teacherId,
            'coveredTeachers' => $covered
                ? User::whereIn('id', $covered)->orderBy('name')->get(['id', 'name'])->map(fn ($t) => ['id' => $t->id, 'name' => $t->name])->values()
                : [],
        ]);
    }

    // ── GET /class-records/wat/print ──────────────────────────────────────────

    /**
     * Streams the WAT as a server-rendered PDF (mPDF), replacing the earlier
     * browser-print (window.print()) approach. Chromium's interactive Print
     * Preview pipeline (what window.print() triggers) does not paginate
     * fixed-position repeating headers/footers the same way its headless
     * --print-to-pdf pipeline does — a long week's form would render as a
     * single page in Print Preview no matter how much content overflowed.
     * mPDF generates the finished, already-paginated PDF bytes server-side,
     * independent of whichever browser later opens it — same pattern already
     * used by IT Job Requests, PDS, SALN, and PPMP exports in this app.
     */
    public function printForm(Request $request): StreamedResponse
    {
        $user = Auth::user();
        $sy = $this->currentSchoolYear();
        $term = $this->currentAcademicTerm($sy);

        // Printing (and reviewing) remain Coordinator/ACIDAA/admin-only —
        // subject teachers can view the WAT but not generate or sign the
        // consolidated print form for a section they merely teach in.
        $canReview = $this->canReview($user, $sy->id);
        $isCoordinator = $this->advisoryScope->sectionIds($user, $term->id, 'wat') !== [];
        abort_unless($isCoordinator || $canReview, 403);

        $sectionId = (int) $request->query('section');
        $sections = $this->accessibleSections($user, $sy->id, $term->id, $canReview, $isCoordinator);
        abort_unless($sections->pluck('id')->contains($sectionId), 403, 'You do not have access to that section.');

        $weekStart = Carbon::parse($request->query('week', now()->toDateString()))
            ->startOfWeek(Carbon::MONDAY)->toDateString();

        $coordinatorUserId = $this->advisoryScope
            ->adviserUserIdsBySection($term->id, [$sectionId])
            ->get($sectionId);
        $coordinatorName = $coordinatorUserId
            ? $this->nameFormatter->formal(User::findOrFail($coordinatorUserId))
            : null;

        $acidaaUserId = $this->acidaaAssignmentQuery($sy->id)->latest('id')->value('user_id');

        $cidChief = $this->signoff->cidChiefForSchoolYear($sy->id);

        $section = $sections->firstWhere('id', $sectionId);
        $wat = WatRuleService::weekData($sectionId, $sy->id, $weekStart);

        $watReview = $this->watReviews->find($sectionId, $sy->id, $weekStart);

        return $this->renderPdf($section, $wat, [
            'signatures' => $this->watReviews->signaturesFor($watReview),
            'watReview' => $watReview,
            'coordinatorName' => $coordinatorName,
            'acidaaName' => $acidaaUserId ? $this->nameFormatter->formal(User::findOrFail($acidaaUserId)) : null,
            'cidChiefName' => $cidChief ? $this->nameFormatter->formal($cidChief) : null,
            'schoolYear' => $sy->only(['id', 'name']),
            'revisionNo' => (int) ($watReview?->revision_no ?? 0),
            'revisionChanges' => $watReview && $watReview->revision_no > 0 ? $this->revisionChanges($watReview) : [],
        ]);
    }

    /** Accepted reschedules this revision of the WAT was generated for (printed as "Changes in this revision"). */
    private function revisionChanges(WatReview $review): array
    {
        $ids = \Illuminate\Support\Facades\DB::table('wat_reschedule_reviews')
            ->where('wat_review_id', $review->id)->where('covered_cycle', $review->cycle)->pluck('wat_reschedule_id');

        return \App\Models\ClassRecord\WatReschedule::with(['assessment:id,title', 'classRecord:id,subject_name,category_label', 'requestedBy:id,name'])
            ->whereIn('id', $ids)->orderBy('from_date')->get()
            ->map(fn ($r) => [
                'subject' => $r->classRecord?->category_label ? $r->classRecord->subject_name.' — '.$r->classRecord->category_label : $r->classRecord?->subject_name,
                'title' => $r->assessment?->title,
                'teacher' => $r->requestedBy?->name,
                'from' => $r->from_date->format('D, M j'),
                'to' => $r->to_date->format('D, M j'),
                'reason' => $r->reasonLabel(),
            ])->all();
    }

    /**
     * Builds and streams the WAT PDF. A4 landscape, full-bleed repeating
     * header/footer banner images sized from their own aspect ratio (avoids
     * hardcoding a margin that would silently drift if the images change).
     */
    private function renderPdf(array $section, array $wat, array $extra): StreamedResponse
    {
        $headerPath = public_path('images/report_header_landscape.jpg');
        $footerPath = public_path('images/report_footer_landscape.jpg');

        $hInfo = @getimagesize($headerPath);
        $fInfo = @getimagesize($footerPath);
        $headerMm = $hInfo ? round(($hInfo[1] / $hInfo[0]) * 297) + 3 : 28;
        $footerMm = $fInfo ? round(($fInfo[1] / $fInfo[0]) * 297) + 3 : 28;

        // Decide per-day rowspan chunk boundaries before the real render —
        // mPDF can't split a rowspan cell across a page break, so this picks
        // the split points itself (see WatPdfPaginator) instead of leaving
        // mPDF to push a whole busy day onto the next page and blank out
        // the remaining space on the current one. Margins here mirror
        // .page-body's CSS padding (1mm 10mm 0) via real mPDF page margins
        // instead — an open <div>'s CSS padding does NOT carry over to
        // child tables written in later separate WriteHTML() calls
        // (verified empirically), so native margins are the only way to
        // get the measurement pass's usable width to match the real one.
        $wat['days'] = app(WatPdfPaginator::class)->chunk($section, $wat, $extra['schoolYear'] ?? null, [
            'format' => 'A4',
            'orientation' => 'L',
            'margin_left' => 10,
            'margin_right' => 10,
            'margin_top' => $headerMm + 1,
            'margin_bottom' => $footerMm,
            'tempDir' => sys_get_temp_dir(),
        ]);

        $html = view('class-record.wat-pdf', array_merge(compact('section', 'wat'), $extra))->render();

        // A multi-page WAT embeds the full-resolution header/footer JPEGs on
        // every page — raise the memory limit for this build, same as
        // IssuanceService does for its image-heavy PDFs. Not restored after:
        // PHP errors trying to shrink memory_limit below whatever's already
        // in use once mPDF has actually built the document.
        \App\Support\MemoryLimit::atLeast('256M');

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
        $mpdf->SetHTMLFooter('<img src="'.$footerPath.'" style="width:100%; display:block;">');

        $mpdf->SetTitle("WAT — Grade {$section['level']} {$section['name']} — Week of {$wat['week_start']}");
        $mpdf->WriteHTML($html);

        $pdfBytes = $mpdf->Output('', 'S');
        $filename = 'WAT_G'.$section['level'].'-'.$section['name'].'_'.$wat['week_start'].'.pdf';

        return new StreamedResponse(function () use ($pdfBytes) {
            echo $pdfBytes;
        }, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$filename.'"',
            'Content-Length' => strlen($pdfBytes),
        ]);
    }

    // ── GET /class-records/wat/review ─────────────────────────────────────────

    public function review(Request $request)
    {
        $user = Auth::user();
        $sy = $this->currentSchoolYear();
        abort_unless($this->canReview($user, $sy->id), 403, 'Only the ACIDAA or a class records administrator can review the WAT.');

        $monday = Carbon::parse($request->query('week', now()->toDateString()))->startOfWeek(Carbon::MONDAY);

        $sections = $this->accessibleSections($user, $sy->id, $this->currentAcademicTerm($sy)->id, true, false);
        $reviews = WatReview::with('reviewedBy:id,name')
            ->where('school_year_id', $sy->id)
            ->where('week_start', $monday->toDateString())
            ->get()
            ->keyBy('section_id');

        $summary = $sections->map(function ($section) use ($reviews, $sy, $monday, $user) {
            $week = WatRuleService::weekData($section['id'], $sy->id, $monday->toDateString());
            $weeklyGraded = $week['totals']['graded'];
            $weeklyMajor = $week['totals']['major'];

            return array_merge($section, [
                'graded_count' => $weeklyGraded,
                'major_count' => $weeklyMajor,
                'over_daily' => collect($week['days'])->contains('over_daily', true),
                'over_weekly' => $week['totals']['over_weekly'],
                'review' => $reviews->get($section['id']),
                'workflow' => $this->workflowRow($reviews->get($section['id']), $user),
                // Per-teacher plotting compliance for this section/week —
                // visibility only, see WatRuleService::teacherBreakdown().
                'teacher_breakdown' => WatRuleService::teacherBreakdown(
                    $section['id'],
                    $sy->id,
                    $monday->toDateString(),
                    $week
                ),
            ]);
        });

        return Inertia::render('ClassRecord/Wat/Review', [
            'weekStart' => $monday->toDateString(),
            'summary' => $summary->values(),
            'limits' => [
                'daily_graded' => WatRuleService::DAILY_GRADED_MAX,
                'daily_major' => WatRuleService::DAILY_MAJOR_MAX,
                'weekly_graded' => WatRuleService::WEEKLY_GRADED_MAX,
                'weekly_major' => WatRuleService::WEEKLY_MAJOR_MAX,
            ],
            'schoolYear' => $sy->only(['id', 'name']),
        ]);
    }

    // ── POST /class-records/wat/review (retired) ──────────────────────────────

    /**
     * The single-stage "mark reviewed" is replaced by the signed Coordinator → ACIDAA → CID Chief chain.
     * Kept for one release so a tab opened before the deploy fails with a clear message.
     */
    public function storeReview(Request $request)
    {
        abort(410, 'The Weekly Assessment Tracker is now reviewed by the Homeroom Coordinator, then the ACIDAA, then the CID Chief, each with an e-signature. Please refresh the page.');
    }

    // ── POST /class-records/wat/comment ───────────────────────────────────────

    /** Homeroom Coordinator asks the teachers to revise. Opens the revision window for the week. */
    public function comment(Request $request)
    {
        $validated = $request->validate([
            'section_id' => 'required|integer|exists:sections,id',
            'week_start' => 'required|date',
            'body' => 'required|string|max:2000',
        ]);

        $this->watReviews->comment(
            (int) $validated['section_id'], $this->currentSchoolYear()->id, $validated['week_start'], $request->user(), $validated['body'],
        );

        return back()->with('success', 'Comment sent. The teachers were notified and can revise until you mark the WAT reviewed.');
    }

    // ── POST /class-records/wat/coordinator-review ────────────────────────────

    /** Homeroom Coordinator signs the section-week: it locks for teachers and moves to the ACIDAA. */
    public function coordinatorReview(Request $request)
    {
        $validated = $request->validate([
            'section_id' => 'required|integer|exists:sections,id',
            'week_start' => 'required|date',
            'pin' => 'nullable|string',
            'remarks' => 'nullable|string|max:2000',
        ]);

        $this->watReviews->coordinatorReview(
            (int) $validated['section_id'], $this->currentSchoolYear()->id, $validated['week_start'],
            $request->user(), $validated['pin'] ?? null, $validated['remarks'] ?? null,
        );

        return back()->with('success', 'Weekly Assessment Tracker reviewed and signed. Teachers can no longer modify this week; it is now with the ACIDAA.');
    }

    // ── POST /class-records/wat/coordinator-review-all ────────────────────────

    /** One PIN signs every not-yet-reviewed section this coordinator covers for the week (grade-wide coordinators). */
    public function coordinatorReviewAll(Request $request)
    {
        $validated = $request->validate([
            'week_start' => 'required|date',
            'pin' => 'nullable|string',
        ]);
        $user = $request->user();
        $sy = $this->currentSchoolYear();
        $term = $this->currentAcademicTerm($sy);
        $weekStart = Carbon::parse($validated['week_start'])->startOfWeek(Carbon::MONDAY)->toDateString();

        $mine = $this->unreviewedSectionsOf($user, $sy, $term, $weekStart);
        abort_if($mine->isEmpty(), 422, 'You have no sections left to review for this week.');

        // A user who only covers the coordinator (Access Control → Delegations) must sign with their OWN PIN.
        $this->signatures->assertSigningPin($user, $validated['pin'] ?? null, ! empty($user->coveredUserIds('wat')));

        $done = 0;
        $skipped = [];
        foreach ($mine as $section) {
            try {
                $this->watReviews->coordinatorReview($section['id'], $sy->id, $weekStart, $user, null, null, true);
                $done++;
            } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
                $skipped[] = "Grade {$section['level']} {$section['name']}: ".($e->getMessage() ?: 'could not be signed');
            }
        }

        $message = "{$done} Weekly Assessment Tracker".($done === 1 ? '' : 's').' reviewed and signed.';
        if ($skipped) {
            $message .= ' Skipped — '.implode('; ', $skipped);
        }

        return back()->with($done ? 'success' : 'error', $message);
    }

    // ── POST /class-records/wat/generate-revision ─────────────────────────────

    /** Homeroom Coordinator regenerates a signed week after accepted reschedules; it then needs their new signature. */
    public function generateRevision(Request $request)
    {
        $validated = $request->validate([
            'section_id' => 'required|integer|exists:sections,id',
            'week_start' => 'required|date',
        ]);

        $review = $this->watReviews->find((int) $validated['section_id'], $this->currentSchoolYear()->id, $validated['week_start']);
        abort_if(! $review, 404, 'This week has no signed WAT to revise.');
        $this->watReviews->amend($review, $request->user());

        return back()->with('success', 'Updated WAT generated (Revision '.$review->revision_no.'). Review it and sign to send it to the ACIDAA.');
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private function currentSchoolYear(): SchoolYear
    {
        $sy = SchoolYear::where('is_current', true)->first();
        abort_if(! $sy, 422, 'No current school year is set.');

        return $sy;
    }

    private function currentAcademicTerm(SchoolYear $sy): AcademicTerm
    {
        $term = AcademicTerm::where('school_year_id', $sy->id)->where('is_current', true)->first();
        abort_if(! $term, 422, 'No current academic term is set.');

        return $term;
    }

    private function canReview(User $user, int $schoolYearId): bool
    {
        return $user->hasPermission('class-records.admin')
            || $this->acidaaAssignmentQuery($schoolYearId)->where('user_id', $user->id)->exists();
    }

    private function acidaaAssignmentQuery(int $schoolYearId)
    {
        $designationIds = Designation::whereIn('code', IPCRWorkflowService::ACIDAA_DESIGNATION_CODES)
            ->orWhere('name', 'like', 'Assistant CID Chief for Academic Affairs%')
            ->pluck('id');

        return LoadAssignment::whereIn('designation_id', $designationIds)
            ->where('school_year_id', $schoolYearId);
    }

    /**
     * Sections the user may track: reviewers see every section with class
     * records this SY; Homeroom Coordinators see only their designated
     * section(s)/grade range, resolved via AdvisoryScheduleScopeService from
     * the Designations module (HR_ADV / HR_ACAD categories) — NOT the legacy
     * Section::adviser column, and NOT a function of holding a teaching load.
     * Subject teachers (no coordinator designation) see only the sections
     * where they hold a 'teaching' LoadAssignment — read-only, resolved via
     * teachingSectionIds().
     *
     * Science Core/Elective synthetic sections (SCI- / ELEC- prefixed) are
     * excluded — they aren't homerooms anyone tracks on their own; their
     * assessments are pooled into their grade's real homerooms by
     * WatRuleService instead (see WatRuleService::poolSectionIds()).
     */
    private function accessibleSections(User $user, int $schoolYearId, int $academicTermId, bool $canReview, bool $isCoordinator)
    {
        $sectionIds = ClassRecord::where('school_year_id', $schoolYearId)
            ->whereNotNull('section_id')
            ->distinct()
            ->pluck('section_id');

        // A ClassRecord can end up pointing at a stray/legacy section row
        // (pre-dating the Faculty Loading school_year_id column, or never
        // properly retired) that isn't tagged to the current school year on
        // EITHER the legacy syid or the FL-native school_year_id column —
        // Faculty Loading's own Sections admin page already excludes those
        // the same way. Without this, such a row can surface here as a
        // phantom "extra" section for a grade that otherwise has only one
        // real homeroom of that name.
        $sections = Section::whereIn('id', $sectionIds)
            ->where('sectionname', 'not like', 'SCI-%')
            ->where('sectionname', 'not like', 'ELEC-%')
            ->where(fn ($q) => $q->where('syid', $schoolYearId)->orWhere('school_year_id', $schoolYearId))
            ->get(['id', 'sectionname', 'levelid']);

        if (! $canReview) {
            $scopedSectionIds = $isCoordinator
                ? $this->advisoryScope->sectionIds($user, $academicTermId, 'wat')
                : $this->teachingSectionIds($user, $schoolYearId);
            $sections = $sections->filter(fn ($s) => in_array((int) $s->id, $scopedSectionIds, true));
        }

        return $sections
            ->sortBy([['levelid', 'asc'], ['sectionname', 'asc']])
            ->map(fn ($s) => [
                'id' => $s->id,
                'name' => $s->sectionname,
                'level' => $s->levelid,
            ])
            ->values();
    }

    /**
     * Sections where the user holds a 'teaching' LoadAssignment this school
     * year — the WAT scope for plain subject teachers (view-only; does not
     * grant print or review access).
     *
     * @return array<int>
     */
    private function teachingSectionIds(User $user, int $schoolYearId): array
    {
        return LoadAssignment::whereIn('user_id', $user->actingIds('wat'))
            ->where('school_year_id', $schoolYearId)
            ->where('assignment_type', 'teaching')
            ->whereNotNull('section_id')
            ->pluck('section_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Sections (of those the user can see) whose Homeroom Coordinator IS this user and whose week is not yet
     * signed — the target of "Review all my sections".
     *
     * @return \Illuminate\Support\Collection<int, array{id:int,name:string,level:int}>
     */
    private function unreviewedSectionsOf(User $user, SchoolYear $sy, AcademicTerm $term, string $weekStart)
    {
        $sections = $this->accessibleSections($user, $sy->id, $term->id, $this->canReview($user, $sy->id), true);
        $coordinators = $this->advisoryScope->adviserUserIdsBySection($term->id, $sections->pluck('id'));
        $actingIds = $user->actingIds('wat');
        $mine = $sections->filter(fn ($s) => in_array((int) $coordinators->get($s['id']), $actingIds, true))->values();

        $locked = WatReview::where('school_year_id', $sy->id)->where('week_start', $weekStart)
            ->whereIn('section_id', $mine->pluck('id'))->whereIn('status', array_diff(WatReview::LOCKED_STATUSES, [WatReview::STATUS_AMENDED]))
            ->pluck('section_id')->map(fn ($id) => (int) $id);

        return $mine->reject(fn ($s) => $locked->contains($s['id']))->values();
    }

    /**
     * Everything the WAT page's review panel renders: status, stepper, comment thread, deadline, and
     * what THIS user may do right now.
     */
    private function workflow(User $user, int $sectionId, SchoolYear $sy, AcademicTerm $term, string $weekStart, $sections): array
    {
        $svc = $this->watReviews;
        $review = $svc->find($sectionId, $sy->id, $weekStart);
        $model = $review ?? $svc->preview($sectionId, $sy->id, $weekStart);
        $stage = $review
            ? $svc->actingStage($review, $user)
            : ($svc->canCoordinate($user, $sectionId, $sy->id) ? \App\Services\ClassRecord\WatReviewService::COORDINATOR : null);

        $deadline = WatReview::coordinatorDeadline($weekStart);
        $acidaaDeadline = WatReview::acidaaDeadline($weekStart);
        $locked = $model->isLocked();
        $coordinator = $model->coordinator_user_id ? User::find($model->coordinator_user_id) : null;
        $comments = $review
            ? $review->comments()->with('author:id,name')->get()->map(fn ($c) => [
                'id' => $c->id, 'kind' => $c->kind, 'cycle' => $c->cycle, 'body' => $c->body,
                'author' => $c->author?->name, 'at' => $c->created_at?->toISOString(),
            ])->values()->all()
            : [];

        $rescheduleSvc = app(\App\Services\ClassRecord\WatRescheduleService::class);
        $rescheduleRows = $rescheduleSvc->forWeek($sectionId, $sy->id, $weekStart);

        $batch = ['count' => 0, 'sections' => []];
        if ($stage === \App\Services\ClassRecord\WatReviewService::COORDINATOR) {
            $mine = $this->unreviewedSectionsOf($user, $sy, $term, $weekStart);
            $batch = ['count' => $mine->count(), 'sections' => $mine->map(fn ($s) => "Grade {$s['level']} {$s['name']}")->all()];
        }

        return [
            'id' => $review?->id,
            'status' => $model->status,
            'status_label' => \App\Services\ClassRecord\WatReviewService::statusLabel($review?->status),
            'cycle' => (int) $model->cycle,
            'locked' => $locked,
            'revision_window' => $model->status === WatReview::STATUS_IN_REVIEW,
            'stage' => $stage,
            'can_comment' => $stage === \App\Services\ClassRecord\WatReviewService::COORDINATOR && ! $locked,
            'can_sign' => $stage === \App\Services\ClassRecord\WatReviewService::COORDINATOR && (! $locked || $model->status === WatReview::STATUS_AMENDED),
            'can_act_in_inbox' => in_array($stage, [\App\Services\ClassRecord\WatReviewService::ACIDAA, \App\Services\ClassRecord\WatReviewService::CID], true),
            'coordinator' => $coordinator ? ['id' => $coordinator->id, 'name' => $coordinator->name] : null,
            'timeline' => $svc->timeline($model),
            'comments' => $comments,
            'returned' => $model->returned_at ? [
                'by' => User::whereKey($model->returned_by_id)->value('name'),
                'at' => $model->returned_at->toISOString(),
                'reason' => $model->returned_reason,
            ] : null,
            'deadline' => [
                'at' => $deadline->toISOString(),
                'passed' => now()->greaterThan($deadline),
                'overdue' => ! $locked && now()->greaterThan($deadline),
            ],
            'acidaa_deadline' => [
                'at' => $acidaaDeadline->toISOString(),
                'passed' => now()->greaterThan($acidaaDeadline),
                'overdue' => $model->status !== WatReview::STATUS_APPROVED && $model->status !== WatReview::STATUS_ACIDAA_REVIEWED && now()->greaterThan($acidaaDeadline),
            ],
            'batch' => $batch,
            'revision_no' => (int) $model->revision_no,
            'revision_pending' => $model->isRevisionPending(),
            'can_generate' => $review && $model->isRevisionPending() && $svc->canCoordinate($user, $sectionId, $sy->id)
                && in_array($model->status, [WatReview::STATUS_COORDINATOR_REVIEWED, WatReview::STATUS_ACIDAA_REVIEWED, WatReview::STATUS_APPROVED], true),
            'reschedules' => $rescheduleRows->map(fn ($r) => \App\Services\ClassRecord\WatRescheduleService::present($r) + [
                'can_decide' => $r->isPending() && $rescheduleSvc->canDecide($user, $r),
            ])->values()->all(),
            'has_pin' => ! empty($user->signature_pin),
            'signature_uri' => $this->signatures->getSignatureDataUri($user),
        ];
    }

    /** Compact workflow state for one row of the "Review All Sections" table. */
    private function workflowRow(?WatReview $review, User $user): array
    {
        return [
            'status' => $review?->status ?? 'open',
            'label' => \App\Services\ClassRecord\WatReviewService::statusLabel($review?->status),
            'locked' => (bool) $review?->isLocked(),
            'revision_window' => $review?->status === WatReview::STATUS_IN_REVIEW,
            'stage' => $review ? $this->watReviews->actingStage($review, $user) : null,
            'coordinator' => $review?->coordinator_user_id ? User::whereKey($review->coordinator_user_id)->value('name') : null,
        ];
    }
}
