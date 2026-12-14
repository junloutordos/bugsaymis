<?php

namespace App\Http\Controllers\HR;

use App\Exports\HazardReportExport;
use App\Http\Controllers\Controller;
use App\Models\Committee;
use App\Models\HR\DtrRecord;
use App\Models\HR\HazardExposureNote;
use App\Models\HR\HazardPeriodReview;
use App\Models\HR\UserHazardRiskLevel;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\HR\HazardAdvanceComparison;
use App\Services\HR\DTRService;
use App\Services\HR\HazardAccess;
use App\Services\HR\HazardCommitteeService;
use App\Services\HR\HazardOverviewService;
use App\Services\HR\HazardReportService;
use App\Services\HR\HazardReviewService;
use Carbon\Carbon;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Maatwebsite\Excel\Facades\Excel;
use Mpdf\Mpdf;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Hazard Pay module (HR): overview, report, read-only DTR, risk levels,
 * committee review & endorsement. Access is decided by the hazard.access
 * middleware (hazard.view / hazard.manage permission, or a seat on the linked
 * Hazard Allowance Committee).
 */
class HazardController extends Controller
{
    public function __construct(
        private HazardReportService $report,
        private HazardReviewService $reviews,
        private HazardCommitteeService $committee,
        private HazardAccess $access,
        private HazardOverviewService $overview,
    ) {}

    /** What the module's pages need to decide which controls to show. */
    private function abilities(): array
    {
        $user = Auth::user();

        return [
            'can_manage' => $this->access->canManage($user),
            'can_link'   => $this->access->canLinkCommittee($user),
            'can_reopen' => $this->access->canReopen($user),
        ];
    }

    // ── Overview ────────────────────────────────────────────────────────────

    public function overview(Request $request)
    {
        [$from, $to] = $this->range($request);

        return Inertia::render('Hazard/Overview', array_merge($this->abilities(), [
            'date_from' => $from,
            'date_to'   => $to,
            ...$this->basisProps($request, $from, $to),
            'overview'  => $this->overview->build($from, $to, $this->basis($request), $request->input('cut_off')),
            'review'    => $this->reviewPayload($from, $to, $this->basis($request)),
            'committee' => $this->committeeSummary(),
        ]));
    }

    // ── Report ──────────────────────────────────────────────────────────────

    public function report(Request $request)
    {
        [$from, $to] = $this->range($request);

        $basis    = $this->basis($request);
        $sections = $this->reviews->sections($from, $to, false, $basis, $request->input('cut_off'));

        return Inertia::render('Hazard/Report', array_merge($this->abilities(), [
            'sections'    => $sections,
            'date_from'   => $from,
            'date_to'     => $to,
            ...$this->basisProps($request, $from, $to),
            'review'      => $this->reviewPayload($from, $to, $basis),
            'differences' => $this->differences($from, $to, $basis, $sections),
        ]));
    }

    public function reportPdf(Request $request): StreamedResponse
    {
        [$from, $to] = $this->range($request);

        $basis    = $this->basis($request);
        $sections = $this->reviews->sections($from, $to, false, $basis, $request->input('cut_off'));

        $html = view('hr.dtr.hazard-report-pdf', [
            'sections'  => $sections,
            ...$this->basisProps($request, $from, $to),
            'differences' => $this->differences($from, $to, $basis, $sections),
            'date_from' => $from,
            'date_to'   => $to,
            'committee' => $this->reviews->signatories($from, $to, $basis),
            'review'    => $this->reviewPayload($from, $to, $basis),
            'ocd'       => $this->ocdPayload(),
        ])->render();

        $headerPath = public_path('images/report_header.jpeg');
        $footerPath = public_path('images/report_footer.jpeg');

        // mPDF renders SetHTMLHeader/Footer content within the margin-inset
        // printable width, so margin_top/bottom are sized from each image's
        // aspect ratio at the width it is actually drawn. Landscape: the
        // roster carries ten columns; the letterhead keeps a portrait-ish
        // width (centred) so it doesn't balloon and eat the page.
        $marginLeft  = 12;
        $marginRight = 12;
        $printableWidthMm = 140;

        $hInfo = @getimagesize($headerPath);
        $fInfo = @getimagesize($footerPath);
        $headerMm = $hInfo ? round(($hInfo[1] / $hInfo[0]) * $printableWidthMm) + 3 : 28;
        $footerMm = $fInfo ? round(($fInfo[1] / $fInfo[0]) * $printableWidthMm) + 3 : 28;

        $mpdf = new Mpdf([
            'mode' => 'utf-8',
            'format' => 'A4-L',
            'margin_left' => $marginLeft,
            'margin_right' => $marginRight,
            'margin_top' => $headerMm,
            'margin_bottom' => $footerMm + 5,
            'margin_header' => 0,
            'margin_footer' => 0,
            'tempDir' => sys_get_temp_dir(),
        ]);

        $banner = fn (string $path) => '<div style="text-align:center;"><img src="'.$path.'" style="width:'.$printableWidthMm.'mm;"></div>';
        $mpdf->SetHTMLHeader($banner($headerPath));
        $mpdf->SetHTMLFooter(
            '<div style="text-align:right;font-family:Arial,sans-serif;font-size:7pt;color:#64748b;">Page {PAGENO} of {nbpg}</div>'
            .$banner($footerPath)
        );
        $mpdf->SetTitle(($basis === 'advance' ? 'Hazard Report (Advance) — ' : 'Hazard Report — ')."{$from} to {$to}");
        $mpdf->WriteHTML($html);

        $pdfBytes = $mpdf->Output('', 'S');
        $filename = ($basis === 'advance' ? 'Hazard_Advance_' : 'Hazard_Report_')."{$from}_to_{$to}.pdf";

        return new StreamedResponse(function () use ($pdfBytes) {
            echo $pdfBytes;
        }, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$filename.'"',
            'Content-Length' => strlen($pdfBytes),
        ]);
    }

    public function reportExcel(Request $request)
    {
        [$from, $to] = $this->range($request);

        $basis    = $this->basis($request);
        $sections = $this->reviews->sections($from, $to, true, $basis, $request->input('cut_off'));
        $cutOff   = $this->basisProps($request, $from, $to)['cut_off'];

        return Excel::download(
            new HazardReportExport($sections, $from, $to, $cutOff, $this->differences($from, $to, $basis, $sections)),
            ($basis === 'advance' ? 'Hazard_Advance_' : 'Hazard_Report_')."{$from}_to_{$to}.xlsx",
        );
    }

    /** Day-by-day basis of one employee's Actual Exposure — loaded when a roster row is expanded. */
    public function reportDaily(Request $request, User $user)
    {
        [$from, $to] = $this->range($request);
        $this->abortUnlessOnRoster($user);

        return response()->json($this->report->dailyBreakdown(
            $user, $from, $to, $this->basisProps($request, $from, $to)['cut_off']
        ));
    }

    public function upsertNote(Request $request, User $user)
    {
        $data = $request->validate([
            'period_from'                 => 'required|date',
            'period_to'                   => 'required|date|after_or_equal:period_from',
            'note'                        => 'nullable|string|max:2000',
            'is_reclassification_pending' => 'boolean',
        ]);

        if ($this->reviews->isPeriodFrozen($data['period_from'], $data['period_to'], $this->basis($request))) {
            return back()->with('error', 'This period is under committee review or endorsed — reopen it before editing remarks.');
        }

        $note = HazardExposureNote::firstOrNew([
            'user_id' => $user->id, 'period_from' => $data['period_from'], 'period_to' => $data['period_to'],
        ]);
        $before = $note->exists ? ['note' => $note->note, 'cae' => $note->is_reclassification_pending] : null;

        $note->fill([
            'note'                        => $data['note'] ?? null,
            'is_reclassification_pending' => $data['is_reclassification_pending'] ?? false,
            'updated_by'                  => Auth::id(),
        ])->save();

        AuditLogger::log([
            'action' => 'hazard_note_updated', 'auditable_type' => User::class, 'auditable_id' => $user->id,
            'old_values' => $before,
            'new_values' => ['period' => "{$data['period_from']} to {$data['period_to']}", 'note' => $note->note, 'cae' => $note->is_reclassification_pending],
        ]);

        return back()->with('success', "Remarks updated for {$user->name}.");
    }

    // ── Read-only DTR ───────────────────────────────────────────────────────

    public function dtrIndex(Request $request)
    {
        $month = $this->month($request);
        [$y, $m] = explode('-', $month);

        $roster = $this->report->rosterQuery()->orderBy('name')->get(['id', 'name', 'position', 'badge_id', 'emp_category']);

        $summaries = DtrRecord::query()
            ->selectRaw('user_id,
                SUM(attendance_status = "present")  as present_count,
                SUM(attendance_status = "absent")   as absent_count,
                SUM(attendance_status = "half_day") as half_day_count,
                SUM(attendance_status = "on_leave") as on_leave_count,
                SUM(attendance_status = "wfh")      as wfh_count,
                SUM(late_minutes > 0)               as late_days,
                ROUND(SUM(hours_worked), 2)         as total_hours,
                ROUND(SUM(late_minutes), 0)         as total_late,
                ROUND(SUM(undertime_minutes), 0)    as total_ut')
            ->whereIn('user_id', $roster->pluck('id'))
            ->whereYear('work_date', $y)->whereMonth('work_date', $m)
            ->groupBy('user_id')->get()->keyBy('user_id');

        return Inertia::render('Hazard/DtrIndex', array_merge($this->abilities(), [
            'month' => $month,
            'rows'  => $roster->map(fn (User $u) => [
                'user_id'  => $u->id,
                'name'     => $u->name,
                'position' => $u->position,
                'badge_id' => $u->badge_id,
                'category' => str_contains($u->emp_category, 'Non-Teaching') ? 'Non-Teaching' : 'Teaching',
                'summary'  => ($s = $summaries->get($u->id)) ? $s->toArray() : null,
            ])->values(),
        ]));
    }

    public function dtrShow(Request $request, User $user, DTRService $dtr)
    {
        $this->abortUnlessOnRoster($user);

        $month = $this->month($request);
        [$y, $m] = explode('-', $month);
        $from = "$y-$m-01";
        $to   = Carbon::parse($from)->endOfMonth()->toDateString();

        $records = DtrRecord::where('user_id', $user->id)
            ->whereBetween('work_date', [$from, $to])
            ->with('schedule', 'leaveApplication.leaveType', 'holiday')
            ->orderBy('work_date')->get();

        $passes = $dtr->gatepassPassesForBadges([(string) $user->badge_id], $from, $to)[(string) $user->badge_id] ?? [];
        $clock  = fn (int $min) => Carbon::today()->addMinutes($min)->format('g:i A');
        $time   = fn (?string $t) => $t ? Carbon::parse($t)->format('g:i A') : null;

        $days = $records->map(function (DtrRecord $r) use ($passes, $clock, $time) {
            $date     = Carbon::parse($r->work_date)->toDateString();
            $schedule = $r->schedule;
            $in       = $schedule?->getTimeIn($date);
            $out      = $schedule?->getTimeOut($date);

            return [
                'date'           => $date,
                'day_type'       => $r->day_type,
                'status'         => $r->attendance_status,
                'detail'         => $r->attendance_status === 'on_leave' ? $r->leaveApplication?->leaveType?->name
                    : ($r->attendance_status === 'holiday' ? $r->holiday?->name : ($r->is_travel ? ($r->travel_remarks ?: 'Official travel') : null)),
                'official_time'  => $in && $out ? $time($in).' – '.$time($out) : null,
                'time_in_am'     => $time($r->time_in_am),
                'time_out_am'    => $time($r->time_out_am),
                'time_in_pm'     => $time($r->time_in_pm),
                'time_out_pm'    => $time($r->time_out_pm),
                'gatepasses'     => array_map(fn ($p) => $clock($p['out']).' – '.$clock($p['in']), $passes[$date] ?? []),
                'hours_worked'   => (float) $r->hours_worked,
                'late_minutes'   => (float) $r->late_minutes,
                'undertime_minutes' => (float) $r->undertime_minutes,
                'penned_pending' => (bool) ($r->penned_submitted_at && ! $r->penned_reviewed_at),
            ];
        })->values();

        AuditLogger::log([
            'action' => 'hazard_dtr_view', 'auditable_type' => User::class, 'auditable_id' => $user->id,
            'new_values' => ['employee' => $user->name, 'month' => $month],
        ]);

        return Inertia::render('Hazard/DtrShow', array_merge($this->abilities(), [
            'employee' => ['id' => $user->id, 'name' => $user->name, 'position' => $user->position, 'badge_id' => $user->badge_id],
            'month'    => $month,
            'days'     => $days,
            'summary'  => [
                'present'     => $records->where('attendance_status', 'present')->count(),
                'absent'      => $records->where('attendance_status', 'absent')->count(),
                'half_day'    => $records->where('attendance_status', 'half_day')->count(),
                'on_leave'    => $records->where('attendance_status', 'on_leave')->count(),
                'wfh'         => $records->where('attendance_status', 'wfh')->count(),
                'late_days'   => $records->where('late_minutes', '>', 0)->count(),
                'total_hours' => round($records->sum('hours_worked'), 2),
                'total_late'  => round($records->sum('late_minutes')),
                'total_ut'    => round($records->sum('undertime_minutes')),
            ],
        ]));
    }

    // ── Risk levels ─────────────────────────────────────────────────────────

    public function riskLevels(Request $request)
    {
        $today  = now()->toDateString();
        $roster = $this->report->rosterQuery()->orderBy('name')->get(['id', 'name', 'position', 'emp_category']);

        $current = UserHazardRiskLevel::whereIn('user_id', $roster->pluck('id'))->effectiveOn($today)->get()
            ->groupBy('user_id')->map(fn ($rows) => $rows->sortByDesc('effective_date')->first());

        return Inertia::render('Hazard/RiskLevels', array_merge($this->abilities(), [
            'rows' => $roster->map(fn (User $u) => [
                'user_id'   => $u->id,
                'name'      => $u->name,
                'position'  => $u->position,
                'category'  => str_contains($u->emp_category, 'Non-Teaching') ? 'Non-Teaching' : 'Teaching',
                'risk_level' => $current->get($u->id)?->risk_level,
                'effective_date' => $current->get($u->id)?->effective_date?->toDateString(),
                'certificate_reference' => $current->get($u->id)?->certificate_reference,
            ])->values(),
        ]));
    }

    public function riskLevelHistory(User $user)
    {
        $this->abortUnlessOnRoster($user);

        return response()->json($user->hazardRiskLevels()->with('creator:id,name')->get());
    }

    /**
     * Records a new DOST certification for an employee. This is always an
     * INSERT, never an update — UserHazardRiskLevel auto-closes whatever
     * certification was previously open, preserving the audit trail and
     * keeping past reports' computations immutable.
     */
    public function storeRiskLevel(Request $request, User $user)
    {
        $this->abortUnlessOnRoster($user);

        $data = $request->validate([
            'risk_level'            => 'required|in:low,high,for_certification',
            'effective_date'        => 'required|date',
            'certificate_reference' => 'nullable|string|max:100',
            'certified_date'        => 'nullable|date',
            'remarks'               => 'nullable|string',
        ]);

        try {
            DB::transaction(fn () => $user->hazardRiskLevels()->create($data));
        } catch (\InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        AuditLogger::log([
            'action' => 'hazard_risk_level_recorded', 'auditable_type' => User::class, 'auditable_id' => $user->id,
            'new_values' => ['employee' => $user->name] + $data,
        ]);

        return back()->with('success', "Hazard risk level recorded for {$user->name}.");
    }

    // ── Review & endorsement ────────────────────────────────────────────────

    public function reviews(Request $request)
    {
        [$from, $to] = $this->range($request);

        return Inertia::render('Hazard/Review', array_merge($this->abilities(), [
            'date_from' => $from,
            'date_to'   => $to,
            ...$this->basisProps($request, $from, $to),
            'review'    => $this->reviewPayload($from, $to, $this->basis($request)),
            'history'   => $this->reviews->history(),
            'committee' => $this->committeeSummary(),
        ]));
    }

    public function submitReview(Request $request)
    {
        $data = $request->validate(['period_from' => 'required|date', 'period_to' => 'required|date|after_or_equal:period_from']);

        try {
            $this->reviews->submit(Auth::user(), $data['period_from'], $data['period_to'], $this->basis($request), $request->input('cut_off'));
        } catch (DomainException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Submitted to the Hazard Allowance Committee for endorsement.');
    }

    public function decideReview(Request $request, HazardPeriodReview $review)
    {
        $data = $request->validate(['decision' => 'required|in:endorsed,returned', 'remarks' => 'nullable|string|max:1000']);

        try {
            $updated = $this->reviews->decide($review, Auth::user(), $data['decision'], $data['remarks'] ?? null);
        } catch (DomainException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', $updated->status === HazardPeriodReview::ENDORSED
            ? 'All members have endorsed — the period is endorsed.'
            : ($data['decision'] === 'returned' ? 'Returned to the preparer.' : 'Your endorsement is recorded.'));
    }

    public function reopenReview(Request $request, HazardPeriodReview $review)
    {
        abort_unless($this->access->canReopen(Auth::user()), 403, 'Only the committee chair or HR can reopen a period.');

        $data = $request->validate(['reason' => 'required|string|max:500']);

        try {
            $this->reviews->reopen($review, Auth::user(), $data['reason']);
        } catch (DomainException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Period reopened as a draft.');
    }

    // ── Committee ───────────────────────────────────────────────────────────

    public function committee()
    {
        $committee = $this->committee->committee();

        return Inertia::render('Hazard/Committee', array_merge($this->abilities(), [
            'linked'     => $committee ? [
                'id' => $committee->id, 'name' => $committee->name, 'so_number' => $committee->so_number,
                'issuance_code' => $committee->issuance_code, 'head' => $committee->head?->name,
                'revoked' => $committee->revoked_at !== null,
                'url'     => route('pm-committees.index'),
            ] : null,
            'roster'     => $this->committee->roster(),
            'candidates' => $this->access->canLinkCommittee(Auth::user()) ? $this->committee->candidates() : [],
            'fallback'   => $committee ? [] : $this->committee->signatories(),
        ]));
    }

    public function linkCommittee(Request $request)
    {
        $data = $request->validate(['committee_id' => 'nullable|integer|exists:committees,id']);

        $this->committee->link($data['committee_id'] ?? null, Auth::user());

        return back()->with('success', $data['committee_id'] ? 'Hazard Allowance Committee linked.' : 'Committee link removed.');
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    /** Which computation the request is about: actual unless it asks for the advance. */
    private function basis(Request $request): string
    {
        return $request->input('basis') === HazardPeriodReview::ADVANCE ? HazardPeriodReview::ADVANCE : HazardPeriodReview::ACTUAL;
    }

    /** @return array{basis: string, cut_off: ?string} */
    private function basisProps(Request $request, string $from, string $to): array
    {
        $basis = $this->basis($request);

        return ['basis' => $basis, 'cut_off' => $this->reviews->cutOffFor($from, $to, $basis, $request->input('cut_off'))];
    }

    private function differences(string $from, string $to, string $basis, array $sections): ?array
    {
        return $basis === HazardPeriodReview::ACTUAL
            ? app(HazardAdvanceComparison::class)->differences($from, $to, $sections)
            : null;
    }

    /** @return array{0: string, 1: string} */
    private function range(Request $request): array
    {
        if ($request->filled('date_from') && $request->filled('date_to')) {
            return [$request->input('date_from'), $request->input('date_to')];
        }

        $month = $this->month($request);
        $from  = "$month-01";

        return [$from, Carbon::parse($from)->endOfMonth()->toDateString()];
    }

    private function month(Request $request): string
    {
        $month = (string) $request->input('month', now()->format('Y-m'));

        return preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) ? $month : now()->format('Y-m');
    }

    /** The module only ever shows the people on the hazard roster. */
    private function abortUnlessOnRoster(User $user): void
    {
        abort_unless($this->report->rosterQuery()->whereKey($user->id)->exists(), 404);
    }

    private function committeeSummary(): array
    {
        $committee = $this->committee->committee();

        return [
            'linked'  => $committee !== null,
            'revoked' => $committee?->revoked_at !== null,
            'name'    => $committee?->name,
            'members' => $this->committee->roster()->count(),
        ];
    }

    private function reviewPayload(string $from, string $to, string $basis = HazardPeriodReview::ACTUAL): array
    {
        $review = $this->reviews->find($from, $to, $basis);
        $me     = Auth::id();

        return [
            'id'           => $review?->id,
            'status'       => $review?->status ?? 'draft',
            'prepared_by'  => $review?->preparer?->name,
            'submitted_at' => $review?->submitted_at?->toIso8601String(),
            'endorsed_at'  => $review?->endorsed_at?->toIso8601String(),
            'frozen'       => (bool) $review?->isFrozen(),
            'window_open'  => $review ? app(\App\Services\HR\HazardStatementService::class)->windowOpen($review) : false,
            'deadline'     => $review?->feedback_deadline?->toDateString(),
            'feedback'     => $review && $review->statements()->exists() ? app(\App\Services\HR\HazardStatementService::class)->summary($review) : null,
            'signoffs'     => $review ? $review->signoffs->map(fn ($s) => [
                'user_id'    => $s->user_id,
                'name'       => $s->user?->name,
                'position'   => $s->user?->position,
                'decision'   => $s->decision,
                'remarks'    => $s->remarks,
                'decided_at' => $s->decided_at?->toIso8601String(),
            ])->values() : [],
            'my_decision'  => $review?->signoffs->firstWhere('user_id', $me)?->decision,
        ];
    }

    private function ocdPayload(): array
    {
        $ocd = User::whereHas('roles', fn ($q) => $q->where('name', 'OCD'))->first();

        return ['name' => $ocd?->name, 'position' => $ocd?->position ?? 'Campus Director'];
    }
}
