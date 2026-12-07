<?php

namespace App\Http\Controllers\HR;

use App\Http\Controllers\Controller;
use App\Models\HR\DtrRecord;
use App\Models\HR\LeaveAttendanceConflict;
use App\Services\HR\LeaveAttendanceConflictService;
use App\Services\HR\LeavePartialCancellationService;
use Illuminate\Http\Request;
use Inertia\Inertia;

/** HR review list of approved leave days that have DTR punches. */
class LeaveAttendanceConflictController extends Controller
{
    public function __construct(
        private LeaveAttendanceConflictService $conflicts,
        private LeavePartialCancellationService $partial,
    ) {}

    public function index()
    {
        $open = LeaveAttendanceConflict::open()
            ->with(['user:id,name,division_id', 'leaveApplication.leaveType:id,code,name'])
            ->orderBy('work_date')
            ->get();

        $lockedKeys = DtrRecord::where('is_locked', true)
            ->whereIn('user_id', $open->pluck('user_id')->unique())
            ->whereIn('work_date', $open->map(fn ($c) => $c->work_date->toDateString())->unique())
            ->get(['user_id', 'work_date'])
            ->map(fn ($r) => $r->user_id . '|' . $r->work_date->toDateString())
            ->flip();

        $groups = $open->groupBy('leave_application_id')->map(function ($rows) use ($lockedKeys) {
            $leave = $rows->first()->leaveApplication;
            $all   = $leave->leaveDates();
            $dates = $rows->map(fn ($r) => $r->work_date->toDateString())->all();

            $wholeCancel = LeavePartialCancellationService::daysFor(array_diff($all, $dates)) <= 0;

            return [
                'leave_id'    => $leave->id,
                'control_no'  => $leave->control_no,
                'employee'    => $rows->first()->user?->name,
                'leave_type'  => $leave->leaveType?->name,
                'leave_dates' => $all,
                'whole'       => $wholeCancel,
                // Why only some of this leave's dates can't be dropped, when that is what HR would be doing.
                'blocked_reason' => $wholeCancel ? null : $this->partial->unsupportedReason($leave),
                'days_deducted'  => (float) $leave->days_deducted,
                'rows' => $rows->map(fn ($r) => [
                    'id'      => $r->id,
                    'date'    => $r->work_date->toDateString(),
                    'punches' => $r->punches,
                    'locked'  => $lockedKeys->has($r->user_id . '|' . $r->work_date->toDateString()),
                    'notified' => (bool) $r->notified_at,
                ])->values(),
            ];
        })->sortBy('employee')->values();

        $recent = LeaveAttendanceConflict::whereIn('status', ['cancelled', 'dismissed'])
            ->with(['user:id,name', 'leaveApplication:id,control_no', 'resolvedBy:id,name'])
            ->orderByDesc('resolved_at')->limit(50)->get()
            ->map(fn ($c) => [
                'id' => $c->id, 'employee' => $c->user?->name, 'control_no' => $c->leaveApplication?->control_no,
                'date' => $c->work_date->toDateString(), 'status' => $c->status,
                'by' => $c->resolvedBy?->name, 'at' => $c->resolved_at?->toDateTimeString(), 'remarks' => $c->remarks,
            ]);

        return Inertia::render('HR/Leave/PunchConflicts', [
            'groups' => $groups,
            'recent' => $recent,
        ]);
    }

    public function cancel(Request $request)
    {
        $data = $request->validate([
            'ids'     => 'required|array|min:1',
            'ids.*'   => 'integer',
            'remarks' => 'nullable|string|max:500',
        ]);

        $result = $this->conflicts->cancelDates($data['ids'], $request->user(), $data['remarks'] ?? null);

        $back = back();
        if ($result['cancelled'] > 0) {
            $back = $back->with('success', "{$result['cancelled']} date(s) cancelled; {$result['restored_days']} leave day(s) returned to the employee's credits.");
        }
        if ($result['skipped'] !== []) {
            $back = $back->with($result['cancelled'] > 0 ? 'warning' : 'error', implode(' ', $result['skipped']));
        }

        return $back;
    }

    public function dismiss(Request $request)
    {
        $data = $request->validate([
            'ids'     => 'required|array|min:1',
            'ids.*'   => 'integer',
            'remarks' => 'nullable|string|max:500',
        ]);

        $n = $this->conflicts->dismiss($data['ids'], $request->user(), $data['remarks'] ?? null);

        return back()->with('success', "{$n} date(s) marked as leave taken.");
    }
}
