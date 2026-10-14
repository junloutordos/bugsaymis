<?php

namespace App\Http\Controllers\ClassRecord;

use App\Http\Controllers\Controller;
use App\Models\ClassRecord\ClassRecord;
use App\Models\ClassRecord\ClassRecordQuarterApproval;
use App\Models\User;
use App\Services\ClassRecord\QuarterApprovalService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class ClassRecordQuarterApprovalController extends Controller
{
    public function __construct(private readonly QuarterApprovalService $approvals) {}

    private function out(string $message, ?ClassRecordQuarterApproval $a = null): JsonResponse
    {
        return response()->json(['message' => $message, 'approval' => $a?->fresh()]);
    }

    public function submit(Request $request, ClassRecord $classRecord, int $q): JsonResponse
    {
        $request->validate(['pin' => 'nullable|string']);
        $a = $this->approvals->submit($classRecord, $q, Auth::user(), $request->input('pin'));

        return $this->out("Quarter {$q} submitted for approval and locked.", $a);
    }

    public function coSign(Request $request, ClassRecord $classRecord, int $q): JsonResponse
    {
        $request->validate(['pin' => 'nullable|string']);
        $a = $this->approvals->coSign($classRecord, $q, Auth::user(), $request->input('pin'));

        return $this->out("Signed as a teacher on Quarter {$q}.", $a);
    }

    public function approve(Request $request, ClassRecordQuarterApproval $approval): JsonResponse
    {
        $request->validate(['pin' => 'nullable|string']);
        $this->approvals->approve($approval, Auth::user(), $request->input('pin'));

        return $this->out('Signed. '.($approval->fresh()->status === 'approved' ? 'Approval complete.' : 'Forwarded to the next approver.'), $approval);
    }

    public function return(Request $request, ClassRecordQuarterApproval $approval): JsonResponse
    {
        $data = $request->validate(['reason' => 'required|string|min:1|max:1000']);
        $this->approvals->returnToTeacher($approval, Auth::user(), $data['reason']);

        return $this->out('Returned to the teacher.', $approval);
    }

    public function cancel(ClassRecordQuarterApproval $approval): JsonResponse
    {
        $this->approvals->cancel($approval, Auth::user());

        return $this->out('Withdrawn.', $approval);
    }

    public function requestUnlock(Request $request, ClassRecord $classRecord, int $q): JsonResponse
    {
        $data = $request->validate(['reason' => 'required|string|min:1|max:1000', 'pin' => 'nullable|string']);
        $a = $this->approvals->requestUnlock($classRecord, $q, Auth::user(), $data['reason'], $data['pin'] ?? null);

        return $this->out("Unlock request for Quarter {$q} filed.", $a);
    }

    public function emergencyUnlock(Request $request, ClassRecord $classRecord, int $q): JsonResponse
    {
        $data = $request->validate(['reason' => 'required|string|min:1|max:1000', 'pin' => 'nullable|string']);
        $a = $this->approvals->emergencyUnlock($classRecord, $q, Auth::user(), $data['reason'], $data['pin'] ?? null);

        return $this->out("Quarter {$q} unlocked.", $a);
    }

    public function reassign(Request $request, ClassRecordQuarterApproval $approval): JsonResponse
    {
        $data = $request->validate(['stage' => 'required|in:auh,acidaa', 'user_id' => 'required|integer|exists:users,id']);
        $this->approvals->reassign($approval, $data['stage'], User::findOrFail($data['user_id']), Auth::user());

        return $this->out('Approver reassigned.', $approval);
    }
}
