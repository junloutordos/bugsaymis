<?php

namespace App\Http\Controllers\HR;

use App\Http\Controllers\Controller;
use App\Http\Requests\HR\ManualDtrEditRequest;
use App\Jobs\HR\RegenerateDtrForRange;
use App\Models\HR\DtrRecord;
use App\Models\HR\LeaveApplication;
use App\Models\User;
use App\Models\WFHAttendance;
use App\Services\HR\DTRService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Maatwebsite\Excel\Facades\Excel;
use Mpdf\Mpdf;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DtrRecordController extends Controller
{
    public function index(Request $request)
    {
        $this->authorize('hr.dtr.view');

        $month = $request->input('month', now()->format('Y-m'));
        [$y, $m] = explode('-', $month);

        $summaries = DtrRecord::query()
            ->selectRaw('user_id,
                SUM(CASE WHEN attendance_status = "present"  THEN 1 ELSE 0 END) as present_count,
                SUM(CASE WHEN attendance_status = "absent"   THEN 1 ELSE 0 END) as absent_count,
                SUM(CASE WHEN attendance_status = "half_day" THEN 1 ELSE 0 END) as half_day_count,
                SUM(CASE WHEN attendance_status = "on_leave" THEN 1 ELSE 0 END) as on_leave_count,
                SUM(CASE WHEN attendance_status = "holiday"  THEN 1 ELSE 0 END) as holiday_count,
                SUM(CASE WHEN attendance_status = "wfh"      THEN 1 ELSE 0 END) as wfh_count,
                SUM(CASE WHEN late_minutes > 0              THEN 1 ELSE 0 END) as late_days,
                ROUND(SUM(hours_worked), 2)        as total_hours,
                ROUND(SUM(late_minutes), 0)        as total_late,
                ROUND(SUM(undertime_minutes), 0)   as total_ut,
                ROUND(SUM(overtime_minutes), 0)    as total_ot
            ')
            ->whereYear('work_date', $y)
            ->whereMonth('work_date', $m)
            ->when($request->user_id, fn ($q) => $q->where('user_id', $request->user_id))
            ->groupBy('user_id')
            ->get();

        $userMap = User::whereIn('id', $summaries->pluck('user_id'))
            ->select('id', 'name', 'badge_id', 'emp_category')
            ->get()
            ->keyBy('id');

        $rows = $summaries
            ->map(fn ($s) => array_merge($s->toArray(), ['user' => $userMap->get($s->user_id)]))
            ->sortBy('user.name')
            ->values();

        // Not scoped to the selected month — this is a standing review queue,
        // not a monthly report, so a submission from an earlier month HR
        // hasn't gotten to yet doesn't silently disappear from the badge
        // just because the page is currently viewing a different month.
        $pennedSubmissions = DtrRecord::whereNotNull('penned_submitted_at')
            ->whereNull('penned_reviewed_at')
            ->select(
                'user_id',
                DB::raw("DATE_FORMAT(work_date, '%Y-%m') as submission_month"),
                DB::raw('MIN(penned_submitted_at) as submitted_at'),
                DB::raw('COUNT(*) as entry_count')
            )
            ->groupBy('user_id', 'submission_month')
            ->with('user:id,name')
            ->get()
            ->filter(fn ($r) => $r->user !== null)
            ->map(fn ($r) => [
                'id'               => $r->user_id,
                'name'             => $r->user->name,
                'entry_count'      => $r->entry_count,
                'submitted_at'     => $r->submitted_at,
                'submission_month' => $r->submission_month,
            ])
            ->values();

        return Inertia::render('HR/DTR/Index', [
            'summaries'         => $rows,
            'pennedSubmissions' => $pennedSubmissions,
            'users'             => User::employees()->where('status', 'active')
                ->select('id', 'name', 'badge_id')
                ->orderBy('name')
                ->get(),
            'filters'           => $request->only(['user_id', 'month']),
            'month'             => $month,
        ]);
    }

    public function show(Request $request, User $user)
    {
        $this->authorize('hr.dtr.view');

        $month = $request->input('month', now()->format('Y-m'));
        [$y, $m] = explode('-', $month);

        $dtrService = app(DTRService::class);
        $records = DtrRecord::where('user_id', $user->id)
            ->whereYear('work_date', $y)
            ->whereMonth('work_date', $m)
            ->with('schedule', 'leaveApplication.leaveType', 'pennedReviewedBy:id,name', 'holiday')
            ->orderBy('work_date')
            ->get()
            ->map(function ($record) use ($dtrService) {
                $dateStr  = \Carbon\Carbon::parse($record->work_date)->toDateString();
                $schedule = $record->schedule;
                $record->scheduled_time_in  = $schedule?->getTimeIn($dateStr);
                $record->scheduled_time_out = $schedule?->getTimeOut($dateStr);
                [$record->scheduled_lunch_start, $record->scheduled_lunch_end] = $this->officialLunch($dtrService, $dateStr, $schedule);
                $record->grace_minutes      = $schedule?->grace_period_minutes;
                $record->schedule_name      = $schedule?->name;
                return $record;
            });

        $summary = [
            'present'     => $records->where('attendance_status', 'present')->count(),
            'absent'      => $records->where('attendance_status', 'absent')->count(),
            'half_day'    => $records->where('attendance_status', 'half_day')->count(),
            'on_leave'    => $records->where('attendance_status', 'on_leave')->count(),
            'holiday'     => $records->where('attendance_status', 'holiday')->count(),
            'wfh'         => $records->where('attendance_status', 'wfh')->count(),
            'late_days'   => $records->where('late_minutes', '>', 0)->count(),
            'total_hours' => round($records->sum('hours_worked'), 2),
            'total_late'  => round($records->sum('late_minutes'), 2),
            'total_ut'    => round($records->sum('undertime_minutes'), 2),
            'total_ot'    => round($records->sum('overtime_minutes'), 2),
        ];

        $nonAdvance   = $records->filter(fn ($r) => ! $r->is_advance);
        $hasPenned    = $nonAdvance->contains(fn ($r) =>
            $r->penned_time_in_am || $r->penned_time_out_am ||
            $r->penned_time_in_pm || $r->penned_time_out_pm || $r->penned_remarks
        );
        $allSubmitted = $nonAdvance->isNotEmpty() && $nonAdvance->every(fn ($r) => $r->penned_submitted_at !== null);
        $submitted    = $nonAdvance->filter(fn ($r) => $r->penned_submitted_at !== null);
        $allReviewed  = $allSubmitted && $submitted->every(fn ($r) => $r->penned_reviewed_at !== null);
        $reviewedRecord = $submitted->first(fn ($r) => $r->penned_reviewed_at !== null);

        return Inertia::render('HR/DTR/Show', [
            'employee'       => $user->load('employeeProfile'),
            'records'        => $records,
            'summary'        => $summary,
            'month'          => $month,
            'hasPenned'      => $hasPenned,
            'allSubmitted'   => $allSubmitted,
            'allReviewed'    => $allReviewed,
            'reviewedAt'     => $reviewedRecord?->penned_reviewed_at,
            'reviewedByName' => $reviewedRecord?->pennedReviewedBy?->name,
        ]);
    }

    // ── Employee self-service ──────────────────────────────────────────────────

    public function myDtr(Request $request)
    {
        $this->authorize('dtr.view_own');

        $user  = Auth::user();
        $month = $request->input('month', now()->format('Y-m'));
        [$y, $m] = explode('-', $month);

        // Ensure today's record exists before the nightly cron processes it as
        // "yesterday" — otherwise there is no row to bind a penned entry to.
        if ($month === now()->format('Y-m')) {
            $today = now()->toDateString();
            $hasToday = DtrRecord::where('user_id', $user->id)->where('work_date', $today)->exists();
            if (! $hasToday) {
                app(DTRService::class)->generate($user->id, $today, $today);
            }
        }

        $dtrService = app(DTRService::class);
        $records = DtrRecord::where('user_id', $user->id)
            ->whereYear('work_date', $y)
            ->whereMonth('work_date', $m)
            ->with('schedule', 'leaveApplication.leaveType', 'holiday')
            ->orderBy('work_date')
            ->get()
            ->map(function ($record) use ($dtrService) {
                $dateStr = \Carbon\Carbon::parse($record->work_date)->toDateString();
                $schedule = $record->schedule;
                $record->scheduled_time_in  = $schedule?->getTimeIn($dateStr);
                $record->scheduled_time_out = $schedule?->getTimeOut($dateStr);
                [$record->scheduled_lunch_start, $record->scheduled_lunch_end] = $this->officialLunch($dtrService, $dateStr, $schedule);
                $record->grace_minutes      = $schedule?->grace_period_minutes;
                $record->schedule_name      = $schedule?->name;
                return $record;
            });

        $summary = [
            'present'     => $records->where('attendance_status', 'present')->count(),
            'absent'      => $records->where('attendance_status', 'absent')->count(),
            'half_day'    => $records->where('attendance_status', 'half_day')->count(),
            'on_leave'    => $records->where('attendance_status', 'on_leave')->count(),
            'holiday'     => $records->where('attendance_status', 'holiday')->count(),
            'wfh'         => $records->where('attendance_status', 'wfh')->count(),
            'late_days'   => $records->where('late_minutes', '>', 0)->count(),
            'total_hours' => round($records->sum('hours_worked'), 2),
            'total_late'  => round($records->sum('late_minutes'), 2),
            'total_ut'    => round($records->sum('undertime_minutes'), 2),
            'total_ot'    => round($records->sum('overtime_minutes'), 2),
        ];

        $wfhDateFrom    = "$y-" . str_pad($m, 2, '0', STR_PAD_LEFT) . "-01";
        $wfhDateTo      = date('Y-m-t', strtotime($wfhDateFrom));
        $wfhByDate      = $this->loadWfhByDate($user->id, $wfhDateFrom, $wfhDateTo);
        $gatepassByDate = $this->loadGatepassByDate($user->badge_id, $wfhDateFrom, $wfhDateTo);

        // Advance records are not included in the Submit & Lock flow
        $nonAdvance   = $records->filter(fn ($r) => ! $r->is_advance);
        $hasPenned    = $nonAdvance->contains(fn ($r) =>
            $r->penned_time_in_am || $r->penned_time_out_am ||
            $r->penned_time_in_pm || $r->penned_time_out_pm || $r->penned_remarks
        );
        $allSubmitted = $nonAdvance->isNotEmpty() && $nonAdvance->every(fn ($r) => $r->penned_submitted_at !== null);

        // Resolved independently of the currently viewed month so the banner/button
        // stay accurate even when "tomorrow" rolls into the next calendar month.
        $advanceRecord = DtrRecord::where('user_id', $user->id)
            ->where('is_advance', true)
            ->orderByDesc('work_date')
            ->first();

        return Inertia::render('HR/DTR/My', [
            'unreturned'     => app(\App\Services\HR\GatePassReturnService::class)->noticeFor($user),
            'employee'       => $user->load('employeeProfile'),
            'records'        => $records,
            'summary'        => $summary,
            'month'          => $month,
            'wfhByDate'      => $wfhByDate,
            'gatepassByDate' => $gatepassByDate,
            'hasPenned'      => $hasPenned,
            'allSubmitted'   => $allSubmitted,
            'advanceRecord'  => $advanceRecord,
            'submission'     => $this->mySubmission($user),
            'canMonitor'     => app(\App\Services\HR\DtrSubmissionMonitor::class)->canView($user),
            // Study-leave periods around this month: Partial ones unlock the penned-entry checkbox.
            'studyLeave'     => app(\App\Services\HR\StudyLeaveService::class)
                ->periodsOverlapping($user->id, "{$month}-01", \Carbon\Carbon::parse("{$month}-01")->endOfMonth()->toDateString())
                ->map(fn ($p) => ['type' => $p->type, 'from' => $p->date_from->toDateString(), 'to' => $p->date_to->toDateString()])
                ->values(),
            'lockedRanges'   => \App\Models\HR\DtrSubmission::where('user_id', $user->id)->whereNotNull('locked_at')
                ->get(['date_from', 'date_to'])
                ->map(fn ($r) => ['from' => $r->date_from->toDateString(), 'to' => $r->date_to->toDateString()])->values(),
        ]);
    }

    /** Employee files the signed, printed DTR for a submitted period as a Document Tracking document. */
    public function filePrinted(Request $request, \App\Services\HR\DtrPrintedSubmissionService $printed)
    {
        $this->authorize('dtr.view_own');

        $data = $request->validate([
            'submission_id'      => 'required|integer|exists:dtr_submissions,id',
            'scan'               => 'required|array',
            'scan.name'          => 'required|string|max:255',
            'scan.data_uri'      => 'required|string|max:12000000',
            'extras'             => 'nullable|array|max:5',
            'extras.*.name'      => 'required|string|max:255',
            'extras.*.data_uri'  => 'required|string|max:12000000',
        ]);

        try {
            $doc = $printed->file(Auth::user(), \App\Models\HR\DtrSubmission::findOrFail($data['submission_id']), $data['scan'], $data['extras'] ?? []);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return back()->with('error', collect($e->errors())->flatten()->first());
        }

        return back()->with('success', "Printed DTR filed as {$doc->tracking_no}.");
    }

    /** Where the employee stands on the DTR period they must submit next (null when their category does not submit). */
    private function mySubmission(User $user): ?array
    {
        $svc = app(\App\Services\HR\DtrSubmissionService::class);
        $row = app(\App\Services\HR\DtrSubmissionMonitor::class)->rowsFor(collect([$user]))->first();
        if (! $row) {
            return null;
        }

        $today = now()->startOfDay();
        $from = Carbon::parse($row['period_from']);
        $isPlantilla = $row['group'] === 'plantilla';
        $ended = $isPlantilla ? $today->gt(Carbon::parse($row['period_to'])) : $from->lte($today);

        $reason = match (true) {
            $row['locked']     => 'This period is locked. Ask HR to unlock it.',
            ! $ended           => $isPlantilla ? 'You can submit after the month ends.' : 'Your next period has not started yet.',
            default            => null,
        };

        $printed = $row['printed_stage'] === null ? null : [
            'submission_id' => $row['printed_submission_id'],
            'stage'         => $row['printed_stage'],
            'holder'        => $row['printed_holder'],
            'tracking_no'   => $row['printed_tracking_no'],
            'document_url'  => $row['printed_document_id'] ? route('document-tracking.show', $row['printed_document_id']) : null,
            'period_from'   => $row['last_from'],
            'period_to'     => $row['last_to'],
            'received_at'   => $row['printed_received_at'],
            'can_file'      => in_array($row['printed_stage'], ['not_filed', 'rejected'], true),
        ];

        return $row + [
            'printed'    => $printed,
            'can_submit' => $reason === null,
            'reason'     => $reason,
            'default_to' => $isPlantilla ? $row['period_to'] : min($today->toDateString(), $from->copy()->addDays(14)->toDateString()),
        ];
    }

    public function myDtrChecklist(Request $request)
    {
        $this->authorize('dtr.view_own');

        $user  = Auth::user();
        $month = $request->input('month', now()->format('Y-m'));
        [$y, $m] = explode('-', $month);

        $isCos = in_array($user->emp_category, ['COS Teaching', 'COS Non Teaching']);
        if ($isCos && $request->filled('date_from') && $request->filled('date_to')) {
            $dateFrom = $request->input('date_from');
            $dateTo   = $request->input('date_to');
            if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
                abort(422, 'Invalid date format.');
            }
            $firstDay = $dateFrom;
        } else {
            $dateFrom = "$y-" . str_pad($m, 2, '0', STR_PAD_LEFT) . "-01";
            $dateTo   = date('Y-m-t', strtotime($dateFrom));
            $firstDay = $dateFrom;
        }

        if ($held = $this->heldPrint($user, $dateFrom, $dateTo)) {
            return $held;
        }

        $records = DtrRecord::where('user_id', $user->id)
            ->whereBetween('work_date', [$dateFrom, $dateTo])
            ->with(['schedule', 'leaveApplication.leaveType'])
            ->orderBy('work_date')
            ->get();

        $officialSegments = $this->checklistOfficialTimeSegments($user->id, $dateFrom, $dateTo);
        $officialTimes    = $officialSegments ? end($officialSegments)['times'] : [];
        $pennedEntries = $records->filter(fn ($r) =>
            $r->penned_remarks ||
            $r->penned_time_in_am || $r->penned_time_out_am ||
            $r->penned_time_in_pm || $r->penned_time_out_pm
        )->map(function ($r) {
            $time = $r->penned_time_in_am ?? $r->penned_time_out_am
                 ?? $r->penned_time_in_pm ?? $r->penned_time_out_pm;
            return [
                'date'   => \Carbon\Carbon::parse($r->work_date)->format('m/d/Y'),
                'time'   => $time,
                'reason' => $r->penned_remarks ?? '',
            ];
        })->values();

        $declaredRows = $records->filter(fn ($r) =>
            $r->late_minutes > 0 || $r->undertime_minutes > 0 ||
            $r->attendance_status === 'absent'
        )->map(function ($r) {
            if ($r->attendance_status === 'absent') {
                return ['nature' => 'A', 'date' => \Carbon\Carbon::parse($r->work_date)->format('m/d/Y'), 'minutes' => null, 'reason' => ''];
            }
            return ['nature' => 'T', 'date' => \Carbon\Carbon::parse($r->work_date)->format('m/d/Y'), 'minutes' => (int) round((float) $r->late_minutes + (float) $r->undertime_minutes), 'reason' => ''];
        })->values();

        [$wfhEntries, $gatepassEntries, $leaveEntries] = $this->buildChecklistEntries(
            $user->id, $user->badge_id, $records, $dateFrom, $dateTo
        );

        return Inertia::render('HR/DTR/PrintChecklist', [
            'employee'        => $user->load('employeeProfile'),
            'month'           => $month,
            'date_from'       => $dateFrom,
            'date_to'         => $dateTo,
            'officialTimes'   => $officialTimes,
            'officialTimeSegments' => count($officialSegments) > 1 ? $officialSegments : [],
            'pennedEntries'   => $pennedEntries,
            'declaredRows'    => $declaredRows,
            'wfhEntries'      => $wfhEntries,
            'gatepassEntries' => $gatepassEntries,
            'leaveEntries'    => $leaveEntries,
            'absentCount'     => $records->where('attendance_status', 'absent')->count(),
            'totalTardy'      => (int) round($records->sum(fn ($r) => (float) $r->late_minutes + (float) $r->undertime_minutes)),
        ]);
    }

    public function myPenned(Request $request, DtrRecord $record)
    {
        $this->authorize('dtr.view_own');

        // Employees can only submit penned entries for their own records
        abort_unless($record->user_id === Auth::id(), 403);

        if ($record->is_locked) {
            return back()->with('error', 'This DTR record is locked and cannot be edited.');
        }

        if ($record->penned_submitted_at) {
            return back()->with('error', 'Penned entries have already been submitted for this record. Contact HR to unlock.');
        }

        if (app(\App\Services\HR\DtrSubmissionService::class)->isPennedLocked($record->user_id, Carbon::parse($record->work_date)->toDateString())) {
            return back()->with('error', 'This period is locked. Ask HR to unlock it.');
        }

        // Block penned entries for dates more than one day ahead (only advance records within
        // the COS cut-off window of today+1 are permitted; generate() sets is_advance for those)
        if (Carbon::parse($record->work_date)->gt(now()->addDay()->endOfDay())) {
            return back()->with('error', 'Penned entries for future dates beyond tomorrow are not allowed.');
        }

        $validated = $request->validate([
            'penned_time_in_am'  => 'nullable|date_format:H:i,H:i:s',
            'penned_time_out_am' => 'nullable|date_format:H:i,H:i:s',
            'penned_time_in_pm'  => 'nullable|date_format:H:i,H:i:s',
            'penned_time_out_pm' => 'nullable|date_format:H:i,H:i:s',
            'penned_remarks'     => 'nullable|string|max:255',
            'is_travel'          => 'boolean',
            'travel_remarks'     => 'nullable|string|max:500',
            'is_study_partial'   => 'boolean',
        ]);

        $isStudyPartial = (bool) ($validated['is_study_partial'] ?? false);
        if ($isStudyPartial) {
            // Only employees HR has tagged for Partial Study Leave on this date may claim it, and it
            // needs a reason and cannot be combined with official travel.
            $workDate = Carbon::parse($record->work_date)->toDateString();
            if (! app(\App\Services\HR\StudyLeaveService::class)->periodFor($record->user_id, $workDate, 'partial')) {
                return back()->with('error', 'You are not tagged for Partial Study Leave on this date. Ask HR.');
            }
            if (! empty($validated['is_travel'])) {
                return back()->with('error', 'Choose either Official Travel or Partial Study Leave, not both.');
            }
            if (blank($validated['penned_remarks'] ?? null)) {
                return back()->with('error', 'Enter the remarks for your Partial Study Leave.');
            }
        }

        $updates = [
            'penned_remarks'   => $validated['penned_remarks'] ?? null,
            'is_travel'        => (bool) ($validated['is_travel'] ?? false),
            'travel_remarks'   => $validated['travel_remarks'] ?? null,
            'is_study_partial' => $isStudyPartial,
        ];

        foreach (['time_in_am', 'time_out_am', 'time_in_pm', 'time_out_pm'] as $field) {
            $key = 'penned_' . $field;
            // Only allow penned entry where the biometric slot is empty
            if (! $record->$field) {
                $updates[$key] = isset($validated[$key]) && $validated[$key]
                    ? Carbon::parse($validated[$key])->format('H:i:s')
                    : null;
            }
        }

        $record->update(array_merge($updates, [
            'penned_by' => Auth::id(),
            'penned_at' => now(),
        ]));

        app(DTRService::class)->recompute($record->fresh());

        return back()->with('success', 'Penned entry submitted successfully.');
    }

    /**
     * COS employee self-generates their advance DTR entry for tomorrow (payroll cut-off).
     * Requires the user to be COS Teaching or COS Non Teaching and no advance record to exist yet.
     */
    public function myGenerateAdvance(Request $request, DTRService $dtrService)
    {
        $this->authorize('dtr.view_own');

        $user = Auth::user();

        if (! in_array($user->emp_category ?? '', ['COS Teaching', 'COS Non Teaching'])) {
            return back()->with('error', 'Advance entry generation is only available for COS employees.');
        }

        $tomorrow = now()->addDay()->startOfDay();
        $month    = now()->format('Y-m');
        [$y, $m]  = explode('-', $month);

        $alreadyExists = DtrRecord::where('user_id', $user->id)
            ->where('work_date', $tomorrow->toDateString())
            ->where('is_advance', true)
            ->exists();

        if ($alreadyExists) {
            return back()->with('error', 'An advance entry for tomorrow already exists.');
        }

        $dateFrom = Carbon::create($y, $m, 1)->toDateString();
        $dateTo   = $tomorrow->toDateString();

        $dtrService->generate($user->id, $dateFrom, $dateTo);

        $created = DtrRecord::where('user_id', $user->id)
            ->where('work_date', $tomorrow->toDateString())
            ->where('is_advance', true)
            ->exists();

        if (! $created) {
            return back()->with('error', 'Tomorrow is not a scheduled work day for you — no advance entry is needed.');
        }

        return back()->with('success', 'Advance entry generated. Fill in your expected time below.');
    }

    /**
     * Employee submits all penned entries for the month.
     * Marks every record in the month as penned_submitted, blocking further
     * employee edits. HR / Administrator can reset via unlockPenned().
     */
    public function submitPenned(Request $request, \App\Services\HR\DtrSubmissionService $submissions)
    {
        $this->authorize('dtr.view_own');

        $data = $request->validate([
            'date_from' => 'nullable|date_format:Y-m-d',
            'date_to'   => 'nullable|date_format:Y-m-d',
        ]);

        try {
            $sub = $submissions->submit(Auth::user(), $data['date_from'] ?? null, $data['date_to'] ?? null);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return back()->with('error', collect($e->errors())->flatten()->first());
        }

        return back()->with('success', 'Penned entries submitted for '
            . $sub->date_from->format('M j, Y') . ' – ' . $sub->date_to->format('M j, Y') . '. HR has been notified.');
    }

    /**
     * HR / Administrator unlocks penned entries for an employee's month,
     * allowing them to re-submit corrections. Also clears any prior review —
     * an approval only stands until the next unlock, since the underlying
     * data is being reopened for correction.
     */
    public function unlockPenned(Request $request, User $user)
    {
        $this->authorize('hr.dtr.manage');

        $month = $request->input('month', now()->format('Y-m'));
        [$y, $m] = explode('-', $month);

        $periods = $this->submissionsInMonth($user, $y, $m);
        if ($periods->isNotEmpty()) {
            $svc = app(\App\Services\HR\DtrSubmissionService::class);
            $periods->each(fn ($s) => $svc->unlock($s, Auth::user(), 'Unlocked via the month action'));

            return back()->with('success', "Penned entries unlocked for {$user->name} — {$month}.");
        }

        DtrRecord::where('user_id', $user->id)
            ->whereYear('work_date', $y)
            ->whereMonth('work_date', $m)
            ->whereNotNull('penned_submitted_at')
            ->update([
                'penned_submitted_at' => null,
                'penned_submitted_by' => null,
                'penned_reviewed_at'  => null,
                'penned_reviewed_by'  => null,
            ]);

        return back()->with('success', "Penned entries unlocked for {$user->name} — {$month}.");
    }

    /**
     * HR / Administrator approves an employee's submitted penned entries for
     * the month. This is a review marker, not a payroll finalization lock
     * (that remains is_locked, set separately) — it records that HR has
     * reviewed the self-declared entries, which is also what makes a penned
     * day eligible for Hazard Report exposure (HazardReportService excludes
     * unreviewed penned days).
     */
    public function approvePenned(Request $request, User $user)
    {
        $this->authorize('hr.dtr.manage');

        $month = $request->input('month', now()->format('Y-m'));
        [$y, $m] = explode('-', $month);

        $periods = $this->submissionsInMonth($user, $y, $m)->where('status', 'submitted');
        if ($periods->isNotEmpty()) {
            $svc = app(\App\Services\HR\DtrSubmissionService::class);
            $periods->each(fn ($s) => $svc->approve($s, Auth::user()));

            return back()->with('success', "Penned entries approved for {$user->name} — {$month}.");
        }

        DtrRecord::where('user_id', $user->id)
            ->whereYear('work_date', $y)
            ->whereMonth('work_date', $m)
            ->whereNotNull('penned_submitted_at')
            ->whereNull('penned_reviewed_at')
            ->update([
                'penned_reviewed_at' => now(),
                'penned_reviewed_by' => Auth::id(),
            ]);

        return back()->with('success', "Penned entries approved for {$user->name} — {$month}.");
    }

    public function generate(Request $request, DTRService $dtrService)
    {
        $this->authorize('hr.dtr.manage');

        $data = $request->validate([
            'user_id'   => 'nullable|exists:users,id',
            'category'  => 'nullable|in:all,plantilla,non_plantilla,single',
            'date_from' => 'required|date',
            'date_to'   => 'required|date|after_or_equal:date_from',
        ]);

        $query = User::employees()->where('status', 'active');

        if (!empty($data['user_id'])) {
            $query->where('id', $data['user_id']);
        } elseif (($data['category'] ?? 'all') === 'plantilla') {
            $query->whereIn('emp_category', ['Plantilla Teaching', 'Plantilla Non-Teaching']);
        } elseif (($data['category'] ?? 'all') === 'non_plantilla') {
            $query->whereIn('emp_category', ['COS Teaching', 'COS Non Teaching']);
        }

        $users = $query->get(['id']);

        // One employee is quick; everyone/a whole category loops long enough to hit the
        // load balancer's 60s limit, so it runs on the queue and the requester is notified.
        if ($users->count() <= 1) {
            foreach ($users as $user) {
                $dtrService->generate($user->id, $data['date_from'], $data['date_to']);
            }

            return back()->with('success', 'DTR generated for ' . $users->count() . ' employee(s).');
        }

        // A second click (or another HR user) on the same range must not start a duplicate run.
        $lockKey = 'dtr-generate:' . md5(implode('|', [$data['date_from'], $data['date_to'], $data['category'] ?? 'all']));
        $lock    = Cache::lock($lockKey, 900);
        if (! $lock->get()) {
            return back()->with('error', 'A DTR regeneration for this range is already running. You will be notified when it finishes.');
        }

        RegenerateDtrForRange::dispatch(
            $users->pluck('id')->all(),
            $data['date_from'],
            $data['date_to'],
            Auth::id(),
            $lockKey,
            $lock->owner(),
        );

        return back()->with('success', 'DTR regeneration queued for ' . $users->count() . ' employee(s). You will be notified when it is done.');
    }

    public function printBatch(Request $request)
    {
        $this->authorize('hr.dtr.view');

        // Support explicit date range (non-plantilla) OR month-based (plantilla/all)
        if ($request->filled('date_from') && $request->filled('date_to')) {
            $dateFrom = $request->input('date_from');
            $dateTo   = $request->input('date_to');
        } else {
            $month    = $request->input('month', now()->format('Y-m'));
            [$y, $m]  = explode('-', $month);
            $dateFrom = "$y-" . str_pad($m, 2, '0', STR_PAD_LEFT) . "-01";
            $dateTo   = \Carbon\Carbon::createFromDate($y, $m, 1)->endOfMonth()->format('Y-m-d');
        }

        // Holidays differ by employee category (work suspensions can target one category),
        // so each employee gets the map for their own category; resolved once per category.
        $calendar        = new \App\Services\HR\HolidayCalendar();
        $holidaysFor     = [];
        $holidayMapFor   = function (?string $category) use (&$holidaysFor, $calendar, $dateFrom, $dateTo) {
            return $holidaysFor[(string) $category] ??= $calendar->forRange($dateFrom, $dateTo, $category);
        };

        // Resolve which users to print
        $usersQuery = User::employees()->where('status', 'active')->with('employeeProfile');
        if ($request->user_id) {
            $usersQuery->where('id', $request->user_id);
        } elseif ($request->category) {
            $categoryMap = [
                'Plantilla Teaching'     => ['Plantilla Teaching'],
                'Plantilla Non-Teaching' => ['Plantilla Non-Teaching'],
                'COS Teaching'           => ['COS Teaching'],
                'COS Non Teaching'       => ['COS Non Teaching'],
                'plantilla'              => ['Plantilla Teaching', 'Plantilla Non-Teaching'],
                'non_plantilla'          => ['COS Teaching', 'COS Non Teaching'],
            ];
            if (isset($categoryMap[$request->category])) {
                $usersQuery->whereIn('emp_category', $categoryMap[$request->category]);
            }
        }
        $users = $usersQuery->orderBy('name')->get();

        // Employees with unreturned gate passes in the period are left out and listed instead.
        $blocking = app(\App\Services\HR\GatePassReturnService::class)->blockingForMany($users, $dateFrom, $dateTo);
        $held = [];
        $users = $users->reject(function (User $user) use ($blocking, &$held) {
            $passes = $blocking->get($user->id, collect());
            if ($passes->isEmpty()) {
                return false;
            }
            app(\App\Services\HR\GatePassReturnReminderService::class)
                ->noticeBlockedPrint($user, $passes->pluck('gatepass_id')->all(), Auth::id());
            $held[] = ['user_id' => $user->id, 'name' => $user->name, 'passes' => $passes->all()];

            return true;
        })->values();

        // For each user, load their DTR records for the period
        $employees = $users->map(function ($user) use ($dateFrom, $dateTo, $holidayMapFor) {
            $holidays = $holidayMapFor($user->emp_category);
            $records = DtrRecord::where('user_id', $user->id)
                ->whereBetween('work_date', [$dateFrom, $dateTo])
                ->with(['schedule', 'leaveApplication.leaveType'])
                ->orderBy('work_date')
                ->get()
                ->keyBy(fn ($r) => \Carbon\Carbon::parse($r->work_date)->format('Y-m-d'));

            foreach ($records as $date => $rec) {
                if (isset($holidays[$date])) {
                    $rec->holiday_name = $holidays[$date]->name;
                }
            }

            $totalLate   = $records->sum('late_minutes');
            $totalUt     = $records->sum('undertime_minutes');
            $totalTardy  = $totalLate + $totalUt;

            return [
                'user'                => $user,
                'records'             => $records,
                'holidays'            => $holidays->map(fn ($h) => [
                    'name'     => $h->name,
                    'type'     => $h->type,
                    'coverage' => $h->coverage,
                    'label'    => $h->coverageLabel(),
                    'start_time' => $h->start_time,
                    'end_time'   => $h->end_time,
                ]),
                'supervisor'          => $this->resolveSupervisor($user),
                'total_tardy_hours'   => (int) floor($totalTardy / 60),
                'total_tardy_minutes' => (int) ($totalTardy % 60),
            ];
        })->values();

        return Inertia::render('HR/DTR/PrintBatch', [
            'held'       => $held,
            'employees'  => $employees,
            'date_from'  => $dateFrom,
            'date_to'    => $dateTo,
        ]);
    }

    /**
     * The "DTR held" page when unreturned gate passes fall inside the period (see GatePassReturnService),
     * else null. No role is exempt; HR releases a DTR explicitly instead.
     */
    private function heldPrint(User $employee, string $from, string $to): ?\Inertia\Response
    {
        $passes = app(\App\Services\HR\GatePassReturnService::class)->blockingFor($employee, $from, $to);
        if ($passes->isEmpty()) {
            return null;
        }

        $viewer = Auth::user();
        app(\App\Services\HR\GatePassReturnReminderService::class)
            ->noticeBlockedPrint($employee, $passes->pluck('gatepass_id')->all(), $viewer->id);

        return Inertia::render('HR/DTR/PrintBlocked', [
            'employee'   => ['id' => $employee->id, 'name' => $employee->name],
            'passes'     => $passes->all(),
            'dateFrom'   => $from,
            'dateTo'     => $to,
            'isSelf'     => $viewer->id === $employee->id,
            'canRelease' => $viewer->id !== $employee->id && $viewer->hasPermission('hr.gatepass.returns.manage'),
        ]);
    }

    /**
     * Resolve the DTR "Verified" signatory for a user: their division chief,
     * falling back to the Office of the Campus Director head if the user has
     * no division or no chief assigned. Division chiefs are verified by OCD.
     */
    private function resolveSupervisor(User $user): ?array
    {
        // A user who is themselves the chief of any active division (even a
        // teaching one, e.g. a Division Chief who also carries a teaching
        // load) is verified by OCD directly — an Academic Unit Head or a
        // fellow division chief does not outrank a division chief.
        $isDivisionChief = DB::table('divisions')
            ->where('division_chief_id', $user->id)
            ->where('status', '<>', 'inactive')
            ->exists();

        if ($isDivisionChief) {
            return $this->resolveOcdSignatory();
        }

        // Teaching staff (Plantilla or COS) are verified as to prescribed
        // office hours by their Academic Unit Head, not the CID Chief /
        // division chief. Reuse the IPCR service's AUH resolver; fall back
        // to the division-chief chain when no academic unit is resolvable.
        if (in_array($user->emp_category, ['Plantilla Teaching', 'COS Teaching'], true)) {
            $auh = app(\App\Services\PerformanceManagement\IPCRWorkflowService::class)
                ->academicUnitHeadFor($user);
            if ($auh && (int) $auh->id !== (int) $user->id) {
                return ['name' => $auh->name, 'position' => $auh->position ?? 'Academic Unit Head'];
            }
        }

        if ($user->division_id) {
            $division = DB::table('divisions')->where('id', $user->division_id)->first();
            if ($division?->division_chief_id) {
                if ((int) $division->division_chief_id === (int) $user->id) {
                    return $this->resolveOcdSignatory();
                }

                $chief = User::find($division->division_chief_id);
                if ($chief) {
                    return ['name' => $chief->name, 'position' => $chief->position ?? 'Division Chief'];
                }
            }
        }

        return $this->resolveOcdSignatory();
    }

    private function resolveOcdSignatory(): ?array
    {
        $ocdDiv = DB::table('divisions')->where('division_name', 'Office of the Campus Director')->first();
        if ($ocdDiv?->division_chief_id) {
            $d = User::find($ocdDiv->division_chief_id);
            if ($d) {
                return ['name' => $d->name, 'position' => $d->position ?? 'OIC - Campus Director'];
            }
        }

        return null;
    }

    public function printCsc(Request $request, User $user)
    {
        $this->authorize('hr.dtr.view');

        $month = $request->input('month', now()->format('Y-m'));
        [$y, $m] = explode('-', $month);

        $monthStart = \Carbon\Carbon::createFromDate((int) $y, (int) $m, 1);
        if ($held = $this->heldPrint($user, $monthStart->copy()->startOfMonth()->toDateString(), $monthStart->copy()->endOfMonth()->toDateString())) {
            return $held;
        }

        $holidays   = (new \App\Services\HR\HolidayCalendar())
            ->forRange($monthStart->toDateString(), $monthStart->copy()->endOfMonth()->toDateString(), $user->emp_category);

        $records = DtrRecord::where('user_id', $user->id)
            ->whereYear('work_date', $y)
            ->whereMonth('work_date', $m)
            ->with(['schedule', 'leaveApplication.leaveType'])
            ->orderBy('work_date')
            ->get()
            ->keyBy(fn ($r) => \Carbon\Carbon::parse($r->work_date)->format('Y-m-d'));

        // Attach holiday name to records
        foreach ($records as $date => $rec) {
            if (isset($holidays[$date])) {
                $rec->holiday_name = $holidays[$date]->name;
            }
        }

        // Supervisor: division chief, fallback to OCD head
        $supervisor = $this->resolveSupervisor($user);

        $totalLate  = $records->sum('late_minutes');
        $totalUt    = $records->sum('undertime_minutes');
        $totalTardy = $totalLate + $totalUt;

        return Inertia::render('HR/DTR/PrintCsc', [
            'employee'          => $user->load('employeeProfile'),
            'records'           => $records,
            'month'             => $month,
            'holidays'          => $holidays->map(fn ($h) => [
                'name'     => $h->name,
                'type'     => $h->type,
                'coverage' => $h->coverage,
                'label'    => $h->coverageLabel(),
                'start_time' => $h->start_time,
                'end_time'   => $h->end_time,
            ]),
            'supervisor'        => $supervisor,
            'totalTardyHours'   => (int) floor($totalTardy / 60),
            'totalTardyMinutes' => (int) ($totalTardy % 60),
        ]);
    }

    /**
     * Official lunch break ("H:i" start/end) shown beside the scheduled in/out on
     * the DTR pages: the window DTR computes against, else the standard 12:00-13:00
     * (same default as the checklist). [null, null] for overnight shifts, rest days
     * and records without a schedule.
     *
     * @return array{0: ?string, 1: ?string}
     */
    private function officialLunch(DTRService $dtr, string $dateStr, ?\App\Models\HR\EmployeeSchedule $schedule): array
    {
        if (! $schedule || ! $schedule->isWorkDay($dateStr) || $schedule->isOvernightShift($dateStr)) {
            return [null, null];
        }

        $lunch = $dtr->resolvedLunchWindow($dateStr, $schedule) ?? ['12:00', '13:00'];

        return [substr($lunch[0], 0, 5), substr($lunch[1], 0, 5)];
    }

    /**
     * Official Time block of the DTR checklist: the employee's HR-approved
     * work schedule for each weekday, split into segments when a different
     * approved schedule takes effect inside the printed period.
     *
     * Each segment: { from, to, times: { Mon: {time_in, time_out, lunch_start,
     * lunch_end}, ... } }. Lunch is the window DTR computes against (the
     * schedule's own if valid, else the official-time lunch); when none is
     * usable it defaults to 12:00–1:00 PM, and overnight shifts get none.
     * Consecutive segments with identical times are merged.
     *
     * @return list<array{from: string, to: string, times: array<string, array<string, ?string>>}>
     */
    private function checklistOfficialTimeSegments(int $userId, string $dateFrom, string $dateTo): array
    {
        $approved = \App\Models\HR\EmployeeSchedule::where('user_id', $userId)
            ->where('status', 'approved')
            ->where('effective_date', '<=', $dateTo)
            ->where(fn ($q) => $q->whereNull('end_date')->orWhere('end_date', '>=', $dateFrom))
            ->orderByDesc('effective_date')
            ->orderByDesc('id')
            ->get();

        // Same fallback as DTR generation, but newest-first: closed schedules keep is_default.
        $fallback = null;
        $fallbackLoaded = false;

        $segments = [];
        $cursor = \Carbon\Carbon::parse($dateFrom)->startOfDay();
        $end    = \Carbon\Carbon::parse($dateTo)->startOfDay();

        for ($n = 0; $cursor->lte($end) && $n < 400; $n++, $cursor->addDay()) {
            $date = $cursor->toDateString();

            $schedule = $approved->first(fn ($s) =>
                $s->effective_date->toDateString() <= $date
                && ($s->end_date === null || $s->end_date->toDateString() >= $date)
            );
            if (! $schedule) {
                if (! $fallbackLoaded) {
                    $fallback = \App\Models\HR\EmployeeSchedule::where('user_id', $userId)
                        ->where('status', 'approved')
                        ->where('is_default', true)
                        ->orderByDesc('effective_date')
                        ->orderByDesc('id')
                        ->first();
                    $fallbackLoaded = true;
                }
                $schedule = $fallback;
            }

            $last = count($segments) - 1;
            if ($last < 0 || $segments[$last]['schedule']?->id !== $schedule?->id) {
                $segments[] = ['schedule' => $schedule, 'from' => $date, 'to' => $date, 'dates' => []];
                $last++;
            }
            $segments[$last]['to'] = $date;

            $dow = $cursor->format('D');
            if (in_array($dow, ['Mon', 'Tue', 'Wed', 'Thu', 'Fri'], true)) {
                $segments[$last]['dates'][$dow] ??= $date;
            }
        }

        $dtr = app(DTRService::class);
        $out = [];
        foreach ($segments as $seg) {
            $schedule = $seg['schedule'];
            if (! $schedule) {
                continue;
            }

            $times = [];
            foreach ($seg['dates'] as $dow => $date) {
                if (! $schedule->isWorkDay($date)) {
                    continue;
                }

                $lunch = [null, null];
                if (! $schedule->isOvernightShift($date)) {
                    $lunch = $dtr->resolvedLunchWindow($date, $schedule) ?? ['12:00', '13:00'];
                }

                $times[$dow] = [
                    'time_in'     => $schedule->getTimeIn($date),
                    'time_out'    => $schedule->getTimeOut($date),
                    'lunch_start' => $lunch[0] ? substr($lunch[0], 0, 5) : null,
                    'lunch_end'   => $lunch[1] ? substr($lunch[1], 0, 5) : null,
                ];
            }
            if (! $times) {
                continue;
            }

            $prev = count($out) - 1;
            if ($prev >= 0 && $this->sameOfficialTimes($out[$prev]['times'], $times)) {
                $out[$prev]['to'] = $seg['to'];
                $out[$prev]['times'] += array_diff_key($times, $out[$prev]['times']);
                continue;
            }
            $out[] = ['from' => $seg['from'], 'to' => $seg['to'], 'times' => $times];
        }

        return $out;
    }

    /** True when two weekday maps agree on every weekday they both define. */
    private function sameOfficialTimes(array $a, array $b): bool
    {
        foreach (array_intersect_key($a, $b) as $day => $row) {
            if ($row !== $b[$day]) {
                return false;
            }
        }

        return (bool) array_intersect_key($a, $b);
    }

    public function printChecklist(Request $request, User $user)
    {
        $this->authorize('hr.dtr.view');

        $month = $request->input('month', now()->format('Y-m'));
        [$y, $m] = explode('-', $month);

        $isCos = in_array($user->emp_category, ['COS Teaching', 'COS Non Teaching']);
        if ($isCos && $request->filled('date_from') && $request->filled('date_to')) {
            $dateFrom = $request->input('date_from');
            $dateTo   = $request->input('date_to');
            if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
                abort(422, 'Invalid date format.');
            }
            $firstDay = $dateFrom;
        } else {
            $dateFrom = "$y-" . str_pad($m, 2, '0', STR_PAD_LEFT) . "-01";
            $dateTo   = date('Y-m-t', strtotime($dateFrom));
            $firstDay = $dateFrom;
        }

        if ($held = $this->heldPrint($user, $dateFrom, $dateTo)) {
            return $held;
        }

        $records = DtrRecord::where('user_id', $user->id)
            ->whereBetween('work_date', [$dateFrom, $dateTo])
            ->with(['schedule', 'leaveApplication.leaveType'])
            ->orderBy('work_date')
            ->get();

        $officialSegments = $this->checklistOfficialTimeSegments($user->id, $dateFrom, $dateTo);
        $officialTimes    = $officialSegments ? end($officialSegments)['times'] : [];

        // Penned entries: any record with penned time or remarks
        $pennedEntries = $records->filter(fn ($r) =>
            $r->penned_remarks ||
            $r->penned_time_in_am || $r->penned_time_out_am ||
            $r->penned_time_in_pm || $r->penned_time_out_pm
        )->map(function ($r) {
            $time = $r->penned_time_in_am ?? $r->penned_time_out_am
                 ?? $r->penned_time_in_pm ?? $r->penned_time_out_pm;
            return [
                'date'   => \Carbon\Carbon::parse($r->work_date)->format('m/d/Y'),
                'time'   => $time,
                'reason' => $r->penned_remarks ?? '',
            ];
        })->values();

        // Declared tardy/undertime and absences combined, ordered by date
        $declaredRows = $records->filter(fn ($r) =>
            $r->late_minutes > 0 || $r->undertime_minutes > 0 ||
            $r->attendance_status === 'absent'
        )->map(function ($r) {
            if ($r->attendance_status === 'absent') {
                return [
                    'nature'  => 'A',
                    'date'    => \Carbon\Carbon::parse($r->work_date)->format('m/d/Y'),
                    'minutes' => null,
                    'reason'  => '',
                ];
            }
            return [
                'nature'  => 'T',
                'date'    => \Carbon\Carbon::parse($r->work_date)->format('m/d/Y'),
                'minutes' => (int) round((float) $r->late_minutes + (float) $r->undertime_minutes),
                'reason'  => '',
            ];
        })->values();

        $absentCount = $records->where('attendance_status', 'absent')->count();
        $totalTardy  = (int) round($records->sum(
            fn ($r) => (float) $r->late_minutes + (float) $r->undertime_minutes
        ));

        [$wfhEntries, $gatepassEntries, $leaveEntries] = $this->buildChecklistEntries(
            $user->id, $user->badge_id, $records, $dateFrom, $dateTo
        );

        return Inertia::render('HR/DTR/PrintChecklist', [
            'employee'        => $user->load('employeeProfile'),
            'month'           => $month,
            'date_from'       => $dateFrom,
            'date_to'         => $dateTo,
            'officialTimes'   => $officialTimes,
            'officialTimeSegments' => count($officialSegments) > 1 ? $officialSegments : [],
            'pennedEntries'   => $pennedEntries,
            'declaredRows'    => $declaredRows,
            'wfhEntries'      => $wfhEntries,
            'gatepassEntries' => $gatepassEntries,
            'leaveEntries'    => $leaveEntries,
            'absentCount'     => $absentCount,
            'totalTardy'      => $totalTardy,
        ]);
    }

    public function edit(ManualDtrEditRequest $request, DtrRecord $record)
    {
        if ($record->is_locked) {
            return back()->with('error', 'This DTR record is locked and cannot be edited.');
        }

        $validated = $request->validated();

        $record->update(array_merge($validated, [
            'processed_by'             => Auth::id(),
            'processed_at'             => now(),
            'time_manually_edited'     => true,
            'manually_edited_by_admin' => Auth::user()->isSuperAdmin(),
        ]));

        if ($record->wfh_attendance_id) {
            $workDate   = Carbon::parse($record->work_date)->format('Y-m-d');
            $toDatetime = fn (?string $t) => $t ? Carbon::parse("$workDate $t") : null;

            WFHAttendance::where('id', $record->wfh_attendance_id)->update([
                'time_in'   => $toDatetime($validated['time_in_am']  ?? null),
                'break_out' => $toDatetime($validated['time_out_am'] ?? null),
                'break_in'  => $toDatetime($validated['time_in_pm']  ?? null),
                'time_out'  => $toDatetime($validated['time_out_pm'] ?? null),
            ]);

            $record->update(['wfh_overridden' => true]);
        }

        app(DTRService::class)->recompute($record->fresh());

        return back()->with('success', 'DTR record updated and recomputed.');
    }

    public function penned(Request $request, DtrRecord $record)
    {
        $this->authorize('hr.dtr.manage');

        if ($record->is_locked) {
            return back()->with('error', 'This DTR record is locked.');
        }

        // Block entries for dates more than one day ahead
        if (Carbon::parse($record->work_date)->gt(now()->addDay()->endOfDay())) {
            return back()->with('error', 'Penned entries for future dates beyond tomorrow are not allowed.');
        }

        $validated = $request->validate([
            'penned_time_in_am'  => 'nullable|date_format:H:i',
            'penned_time_out_am' => 'nullable|date_format:H:i',
            'penned_time_in_pm'  => 'nullable|date_format:H:i',
            'penned_time_out_pm' => 'nullable|date_format:H:i',
            'penned_remarks'     => 'nullable|string|max:255',
            'is_travel'          => 'boolean',
            'travel_remarks'     => 'nullable|string|max:500',
        ]);

        $updates = [
            'penned_remarks'  => $validated['penned_remarks'] ?? null,
            'is_travel'       => (bool) ($validated['is_travel'] ?? false),
            'travel_remarks'  => $validated['travel_remarks'] ?? null,
        ];

        foreach (['time_in_am', 'time_out_am', 'time_in_pm', 'time_out_pm'] as $field) {
            $key = 'penned_' . $field;
            // Only allow penned entry where the biometric slot is empty
            if (! $record->$field) {
                $updates[$key] = isset($validated[$key]) && $validated[$key]
                    ? $validated[$key] . ':00'
                    : null;
            }
        }

        $record->update(array_merge($updates, [
            'penned_by' => Auth::id(),
            'penned_at' => now(),
        ]));

        app(DTRService::class)->recompute($record->fresh());

        return back()->with('success', 'Penned entry saved.');
    }

    /**
     * Recompute late/undertime/overtime for all unlocked records of a user
     * in the requested month, based on their currently active schedule.
     * Used when a schedule is assigned or changed after DTR generation.
     */
    public function recompute(Request $request, User $user, DTRService $dtrService)
    {
        $this->authorize('hr.dtr.manage');

        $month = $request->input('month', now()->format('Y-m'));
        [$y, $m] = explode('-', $month);
        $dateFrom = "$y-" . str_pad($m, 2, '0', STR_PAD_LEFT) . "-01";
        $dateTo   = \Carbon\Carbon::createFromDate($y, $m, 1)->endOfMonth()->format('Y-m-d');

        $count = $dtrService->recomputeForUser($user->id, $dateFrom, $dateTo);

        return back()->with('success', "Recomputed $count record(s) for {$user->name}.");
    }

    public function lock(DtrRecord $record)
    {
        $this->authorize('hr.dtr.manage');

        $record->update(['is_locked' => ! $record->is_locked]);

        return back()->with('success', $record->is_locked ? 'Record locked.' : 'Record unlocked.');
    }

    // ── Private helpers ────────────────────────────────────────────────────────

    /** Period submissions that overlap a calendar month (the legacy month-based actions delegate to these). */
    private function submissionsInMonth(User $user, $y, $m)
    {
        $from = Carbon::create((int) $y, (int) $m, 1)->toDateString();
        $to   = Carbon::create((int) $y, (int) $m, 1)->endOfMonth()->toDateString();

        return \App\Models\HR\DtrSubmission::where('user_id', $user->id)
            ->where('date_from', '<=', $to)->where('date_to', '>=', $from)->get();
    }

    /**
     * Load WFH attendances for the user/month, keyed by date string.
     * Returns array of { time_in, time_out } per date.
     */
    private function loadWfhByDate(int $userId, string $dateFrom, string $dateTo): array
    {
        return WFHAttendance::where('user_id', $userId)
            ->whereBetween('date', [$dateFrom, $dateTo])
            ->get()
            ->mapWithKeys(fn ($w) => [
                Carbon::parse($w->date)->toDateString() => [
                    'time_in'   => $w->time_in   ? Carbon::parse($w->time_in)->format('H:i:s')   : null,
                    'break_out' => $w->break_out  ? Carbon::parse($w->break_out)->format('H:i:s') : null,
                    'break_in'  => $w->break_in   ? Carbon::parse($w->break_in)->format('H:i:s')  : null,
                    'time_out'  => $w->time_out   ? Carbon::parse($w->time_out)->format('H:i:s')  : null,
                ],
            ])
            ->toArray();
    }

    /**
     * Load approved gate passes for the employee/month, keyed by date string.
     * Returns array of { label, type, purpose, actual_timeout, actual_timein, consumed_minutes } per date.
     *
     * Accepted final statuses: 'OCD Approved' (standard flow), 'Approved' (legacy/manual).
     * 'Division Approved' is intentionally excluded — it is an intermediate step, not final.
     */
    private function loadGatepassByDate(?string $badgeId, string $dateFrom, string $dateTo): array
    {
        if (! $badgeId) {
            return [];
        }

        $typeMap = [
            'official business' => 'OB',
            'official time'     => 'OT',
            'undertime'         => 'UT',
        ];

        $rows = DB::table('gatepass')
            ->whereRaw("CAST(badgeNumber AS CHAR) = ?", [(string) $badgeId])
            ->whereIn('status', \App\Models\GatePass::FINAL_STATUSES)
            ->get();

        $result = [];
        foreach ($rows as $gp) {
            try {
                $parsed = Carbon::parse($gp->gatepass_date);
            } catch (\Throwable) {
                continue;
            }
            $dateStr = $parsed->toDateString();
            if ($dateStr < $dateFrom || $dateStr > $dateTo) {
                continue;
            }
            $label   = $typeMap[strtolower(trim($gp->gatepass_type ?? ''))] ?? 'OB';

            // Minutes consumed: actual time out to the recorded (or applied) time in
            $consumedMinutes = 0;
            $actualOut = trim($gp->actual_timeout ?? '');
            $actualIn  = trim($gp->actual_timein  ?? '');
            $untilIn   = \App\Models\GatePass::effectiveTimeIn($gp, $dateStr);
            if ($actualOut !== '' && $untilIn !== null) {
                try {
                    $out = Carbon::parse($actualOut);
                    $in  = Carbon::parse($untilIn);
                    $consumedMinutes = max(0, (int) $out->diffInMinutes($in));
                } catch (\Throwable) {}
            }

            $result[$dateStr] = [
                'label'            => $label,
                'type'             => $gp->gatepass_type ?? '',
                'purpose'          => $gp->purpose ?? '',
                'actual_timeout'   => $actualOut ?: null,
                'actual_timein'    => $actualIn  ?: null,
                'consumed_minutes' => $consumedMinutes,
            ];
        }

        return $result;
    }

    /**
     * Build the WFH, gate-pass, and leave entry arrays for the PrintChecklist view.
     */
    private function buildChecklistEntries(
        int $userId,
        ?string $badgeId,
        \Illuminate\Support\Collection $records,
        string $dateFrom,
        string $dateTo
    ): array {
        // ── WFH entries ───────────────────────────────────────────────────────
        $wfhByDate = $this->loadWfhByDate($userId, $dateFrom, $dateTo);
        $wfhEntries = [];
        foreach ($wfhByDate as $dateStr => $w) {
            $wfhEntries[] = [
                'date'     => Carbon::parse($dateStr)->format('m/d/Y'),
                'time_in'  => $w['time_in'],
                'time_out' => $w['time_out'],
            ];
        }

        // ── Gate pass entries ─────────────────────────────────────────────────
        $gpByDate = $this->loadGatepassByDate($badgeId, $dateFrom, $dateTo);
        $gatepassEntries = [];
        foreach ($gpByDate as $dateStr => $gp) {
            $gatepassEntries[] = [
                'date'    => Carbon::parse($dateStr)->format('m/d/Y'),
                'label'   => $gp['label'],
                'type'    => $gp['type'],
                'purpose' => $gp['purpose'],
            ];
        }

        // ── Leave entries ─────────────────────────────────────────────────────
        $leaveEntries = $records->filter(fn ($r) => $r->attendance_status === 'on_leave')
            ->map(fn ($r) => [
                'date'       => Carbon::parse($r->work_date)->format('m/d/Y'),
                'leave_type' => $r->leaveApplication?->leaveType?->name ?? 'Leave',
                'code'       => $r->leaveApplication?->leaveType?->code ?? 'L',
            ])
            ->values()
            ->toArray();

        return [$wfhEntries, $gatepassEntries, $leaveEntries];
    }
}
