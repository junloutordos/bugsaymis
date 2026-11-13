<?php

namespace App\Http\Controllers\HR;

use App\Http\Controllers\Controller;
use App\Models\HR\DtrSubmission;
use App\Models\HR\DtrSubmissionSetting;
use App\Models\User;
use App\Services\HR\DtrSubmissionService;
use App\Services\HR\DtrSubmissionMonitor;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

class DtrSubmissionController extends Controller
{
    public function __construct(private DtrSubmissionService $svc) {}

    public function index(Request $request, DtrSubmissionMonitor $monitor)
    {
        $viewer = Auth::user();
        abort_unless($monitor->canView($viewer), 403);

        $group = in_array($request->query('group'), ['plantilla', 'non_plantilla'], true) ? $request->query('group') : null;
        $rows = $monitor->rows($viewer, $group);

        return Inertia::render('HR/DTR/Submissions', [
            'rows'      => $rows,
            'counts'    => $monitor->counts($rows),
            'group'     => $group,
            'canManage' => $viewer->hasPermission('hr.dtr.manage') || $viewer->isSuperAdmin(),
            'settings'  => DtrSubmissionSetting::all()->keyBy('group'),
        ]);
    }

    public function approve(DtrSubmission $submission)
    {
        $this->authorize('hr.dtr.manage');

        return $this->attempt(fn () => $this->svc->approve($submission, Auth::user()), 'Period approved.');
    }

    public function lock(Request $request)
    {
        $this->authorize('hr.dtr.manage');
        $data = $request->validate([
            'user_id'   => 'required|exists:users,id',
            'date_from' => 'required|date_format:Y-m-d',
            'date_to'   => 'required|date_format:Y-m-d|after_or_equal:date_from',
            'reason'    => 'nullable|string|max:255',
        ]);

        return $this->attempt(
            fn () => $this->svc->lock(User::findOrFail($data['user_id']), $data['date_from'], $data['date_to'], Auth::user(), $data['reason'] ?? null),
            'Period locked.',
        );
    }

    public function unlock(Request $request, DtrSubmission $submission)
    {
        $this->authorize('hr.dtr.manage');
        $data = $request->validate(['reason' => 'required|string|min:5|max:255']);

        return $this->attempt(fn () => $this->svc->unlock($submission, Auth::user(), $data['reason']), 'Period unlocked.');
    }

    public function bulkLock(Request $request)
    {
        $this->authorize('hr.dtr.manage');
        $data = $request->validate($this->bulkRules());

        $count = $this->svc->bulkLock($data['group'], $data['date_from'], $data['date_to'], Auth::user(), $request->boolean('dry_run'));

        return $request->boolean('dry_run') ? response()->json(['count' => $count]) : back()->with('success', "Locked {$count} employee(s).");
    }

    public function bulkUnlock(Request $request)
    {
        $this->authorize('hr.dtr.manage');
        $dry = $request->boolean('dry_run');
        $data = $request->validate($this->bulkRules() + ['reason' => $dry ? 'nullable|string|max:255' : 'required|string|min:5|max:255']);

        $count = $this->svc->bulkUnlock($data['group'], $data['date_from'], $data['date_to'], Auth::user(), $data['reason'] ?? null, $dry);

        return $dry ? response()->json(['count' => $count]) : back()->with('success', "Unlocked {$count} period(s).");
    }

    public function adjust(Request $request, DtrSubmission $submission)
    {
        $this->authorize('hr.dtr.manage');
        $data = $request->validate(['date_from' => 'required|date_format:Y-m-d', 'date_to' => 'required|date_format:Y-m-d']);

        return $this->attempt(fn () => $this->svc->adjustRange($submission, $data['date_from'], $data['date_to'], Auth::user()), 'Range updated.');
    }

    /** HR nudge: one employee, or everyone currently due/overdue when no user_id is given. At most once per day each. */
    public function remind(Request $request, \App\Services\HR\DtrSubmissionReminderService $reminders, DtrSubmissionMonitor $monitor)
    {
        $this->authorize('hr.dtr.manage');
        $data = $request->validate(['user_id' => 'nullable|exists:users,id']);

        if (! empty($data['user_id'])) {
            $sent = $reminders->remindOne(User::findOrFail($data['user_id'])) ? 1 : 0;

            return back()->with($sent ? 'success' : 'error', $sent ? 'Reminder sent.' : 'Nothing to remind: already reminded today, submitted, or locked.');
        }

        $sent = 0;
        foreach ($monitor->rows(Auth::user()) as $row) {
            if (in_array($row['state'], ['due', 'overdue'], true) && $reminders->remindOne(User::find($row['user_id']))) {
                $sent++;
            }
        }

        return back()->with('success', "Reminded {$sent} employee(s).");
    }

    public function recordReceipt(Request $request, DtrSubmission $submission, \App\Services\HR\DtrPrintedSubmissionService $printed)
    {
        $this->authorize('hr.dtr.manage');
        $data = $request->validate([
            'received_at'          => 'required|date',
            'attachments_complete' => 'required|boolean',
            'note'                 => 'nullable|string|max:255',
        ]);

        return $this->attempt(
            fn () => $printed->recordReceipt($submission, Auth::user(), \Carbon\Carbon::parse($data['received_at']), (bool) $data['attachments_complete'], $data['note'] ?? null),
            'Receipt recorded.',
        );
    }

    public function clearReceipt(DtrSubmission $submission, \App\Services\HR\DtrPrintedSubmissionService $printed)
    {
        $this->authorize('hr.dtr.manage');
        $printed->clearReceipt($submission);

        return back()->with('success', 'Receipt cleared.');
    }

    public function settings(Request $request, string $group)
    {
        $this->authorize('hr.dtr.manage');
        abort_unless(in_array($group, ['plantilla', 'non_plantilla'], true), 404);

        $data = $request->validate([
            'due_days_after_period_end' => 'required|integer|min:0|max:60',
            'expected_cycle_days'       => 'required|integer|min:1|max:31',
            'auto_lock_working_days'    => 'required|integer|min:1|max:30',
            'required_from'             => 'required|date_format:Y-m-d',
        ]);
        DtrSubmissionSetting::forGroup($group)->update($data);

        return back()->with('success', 'Settings saved.');
    }

    private function bulkRules(): array
    {
        return [
            'group'     => 'required|in:plantilla,non_plantilla',
            'date_from' => 'required|date_format:Y-m-d',
            'date_to'   => 'required|date_format:Y-m-d|after_or_equal:date_from',
            'dry_run'   => 'nullable|boolean',
        ];
    }

    private function attempt(callable $fn, string $success)
    {
        try {
            $fn();
        } catch (ValidationException $e) {
            if (isset($e->errors()['reason'])) {
                throw $e;
            }

            return back()->with('error', collect($e->errors())->flatten()->first());
        }

        return back()->with('success', $success);
    }
}
