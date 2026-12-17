<?php

namespace App\Http\Controllers\HR;

use App\Http\Controllers\Controller;
use App\Models\HR\LeaveApplication;
use App\Models\HR\LeaveRecall;
use App\Models\User;
use App\Services\HR\LeaveRecallMemoService;
use App\Services\HR\OcdCancellationScope;
use App\Services\HR\LeaveRecallService;
use App\Services\NotificationService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Recall of approved leave for exigency of service: chief recommends, Campus Director decides, employee acknowledges. */
class LeaveRecallController extends Controller
{
    public function __construct(private LeaveRecallService $recalls) {}

    public function store(Request $request, LeaveApplication $leaveApplication)
    {
        $data = $request->validate([
            'dates'    => 'required|array|min:1',
            'dates.*'  => 'date',
            'exigency' => 'required|string|max:2000',
        ]);

        try {
            $recall = $this->recalls->recommend($leaveApplication, $request->user(), $data['dates'], $data['exigency']);
        } catch (AuthorizationException $e) {
            abort(403, $e->getMessage());
        }

        $this->notifyMany(
            User::whereHas('roles', fn ($q) => $q->where('name', 'OCD'))->where('id', '<>', $leaveApplication->user_id)->get(),
            $recall, 'Recall Awaiting Your Decision', url('/inbox'),
        );

        return back()->with('success', "Recall {$recall->recall_no} recommended — awaiting the Campus Director's decision.");
    }

    public function withdraw(Request $request, LeaveRecall $recall)
    {
        try {
            $this->recalls->withdraw($recall, $request->user());
        } catch (AuthorizationException $e) {
            abort(403, $e->getMessage());
        }

        return back()->with('success', 'Recall withdrawn.');
    }

    public function decide(Request $request, LeaveRecall $recall)
    {
        $data = $request->validate([
            'action'  => 'required|in:approve,reject',
            'remarks' => 'required|string|min:'.LeaveRecallService::MIN_REMARKS.'|max:1000',
        ]);

        return $this->decideFor($request->user(), $recall, $data['action'], $data['remarks']);
    }

    /** Shared by the recall endpoint and the Approvals Inbox. */
    public function decideFor(User $decider, LeaveRecall $recall, string $action, string $remarks)
    {
        $recall->loadMissing('leaveApplication.user');
        $employee = $recall->leaveApplication->user;

        try {
            if ($action === 'reject') {
                $this->recalls->reject($recall, $decider, $remarks);
                $this->notifyMany(User::whereKey($recall->recommended_by)->get(), $recall, 'Recall Declined', route('hr.leave.show', $recall->leave_application_id), $remarks);

                return back()->with('success', 'Recall declined.');
            }

            $done = $this->recalls->approve($recall, $decider, $remarks);
        } catch (AuthorizationException $e) {
            abort(403, $e->getMessage());
        }

        $this->generateMemo($done);

        $show = route('hr.leave.show', $done->leave_application_id);
        $this->notifyMany(collect([$employee]), $done, 'Recalled from Leave', $show, $remarks);
        $this->notifyMany(User::whereKey($done->recommended_by)->get(), $done, 'Recall Approved', $show, $remarks);
        $this->notifyMany($this->usersHolding('hr.leave.cancel.force')->reject(fn (User $u) => in_array($u->id, [$employee->id, $done->recommended_by, $decider->id], true)),
            $done, 'Recall Approved — update DTR and credits if needed', $show);

        $back = back()->with('success', "Recall {$done->recall_no} approved.");
        if ($this->recalls->lockedDtr > 0) {
            $back->with('warning', "{$this->recalls->lockedDtr} locked DTR day(s) still show this leave; unlock them to update.");
        }

        return $back;
    }

    public function acknowledge(Request $request, LeaveRecall $recall)
    {
        try {
            $this->recalls->acknowledge($recall, $request->user());
        } catch (AuthorizationException $e) {
            abort(403, $e->getMessage());
        }

        return back()->with('success', 'Recall acknowledged.');
    }

    /** The recall memorandum, for the employee, the recommending chief, the Campus Director and HR. */
    public function memo(Request $request, LeaveRecall $recall)
    {
        abort_unless($recall->status === LeaveRecall::STATUS_APPROVED, 404);

        $user = $request->user();
        $recall->loadMissing('leaveApplication');
        $allowed = $recall->leaveApplication->user_id === $user->id
            || $recall->recommended_by === $user->id
            || $user->isSuperAdmin()
            || OcdCancellationScope::isOcd($user)
            || $user->hasPermission('hr.leave.monitor.view');
        abort_unless($allowed, 403);

        return response(app(LeaveRecallMemoService::class)->stream($recall), 200, [
            'Content-Type'        => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$recall->recall_no.'.pdf"',
        ]);
    }

    /** The memo is a convenience: a failure here must never undo an approved recall. */
    private function generateMemo(LeaveRecall $recall): void
    {
        try {
            app(LeaveRecallMemoService::class)->generate($recall);
        } catch (\Throwable $e) {
            logger()->error('Leave recall memorandum failed', ['recall' => $recall->id, 'error' => $e->getMessage()]);
        }
    }

    /** @param  iterable<User>  $users */
    private function notifyMany(iterable $users, LeaveRecall $recall, string $label, string $url, ?string $remarks = null): void
    {
        foreach ($users as $user) {
            try {
                NotificationService::notifyUser($user, 'Leave Recall', $recall->recall_no, $label, $url, $remarks);
            } catch (\Throwable $e) {
                logger()->error('Failed to notify about leave recall', ['recall' => $recall->id, 'user' => $user->id, 'error' => $e->getMessage()]);
            }
        }
    }

    /** @return \Illuminate\Support\Collection<int, User> */
    private function usersHolding(string $permission)
    {
        $ids = DB::table('role_user')
            ->join('permission_role', 'permission_role.role_id', '=', 'role_user.role_id')
            ->join('permissions', 'permissions.id', '=', 'permission_role.permission_id')
            ->where('permissions.name', $permission)
            ->pluck('role_user.user_id')->unique();

        return User::whereIn('id', $ids)->where('status', '<>', 'inactive')->get();
    }
}
