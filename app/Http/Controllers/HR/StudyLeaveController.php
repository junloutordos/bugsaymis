<?php

namespace App\Http\Controllers\HR;

use App\Http\Controllers\Controller;
use App\Models\HR\LeaveApplication;
use App\Models\HR\StudyLeavePeriod;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\HR\StudyLeaveService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;

/**
 * Tags employees on Full-time / Partial study leave from List of Employees (HR). It changes the DTR,
 * so it sits behind hr.employees.manage, not the Faculty Loading permission.
 */
class StudyLeaveController extends Controller
{
    /** Approved Study Leave applications of the employee, to back a "system" tag. */
    public function applications(User $user): JsonResponse
    {
        $this->authorize('hr.employees.manage');

        $apps = LeaveApplication::with('leaveType:id,code')
            ->where('user_id', $user->id)->where('status', 'approved')
            ->whereHas('leaveType', fn ($q) => $q->where('code', 'STUDY'))
            ->orderByDesc('date_from')->get()
            ->map(fn ($a) => [
                'id'   => $a->id,
                'from' => Carbon::parse($a->date_from)->toDateString(),
                'to'   => Carbon::parse($a->date_to)->toDateString(),
            ]);

        return response()->json($apps);
    }

    public function store(Request $request, User $user, StudyLeaveService $service): RedirectResponse
    {
        $this->authorize('hr.employees.manage');

        $period = $service->save($user, $this->validated($request), null, Auth::id());
        $this->audit('study_leave_tagged', $user, null, $period);

        return back()->with('success', "Study leave recorded for {$user->name}.");
    }

    public function update(Request $request, StudyLeavePeriod $period, StudyLeaveService $service): RedirectResponse
    {
        $this->authorize('hr.employees.manage');

        $before = $period->only(['type', 'basis', 'date_from', 'date_to', 'reference']);
        $user   = $period->user;
        $period = $service->save($user, $this->validated($request), $period, Auth::id());
        $this->audit('study_leave_updated', $user, $before, $period);

        return back()->with('success', "Study leave updated for {$user->name}.");
    }

    public function destroy(StudyLeavePeriod $period, StudyLeaveService $service): RedirectResponse
    {
        $this->authorize('hr.employees.manage');

        $user   = $period->user;
        $before = $period->only(['type', 'basis', 'date_from', 'date_to', 'reference']);
        $service->remove($period);
        AuditLogger::log([
            'action' => 'study_leave_removed', 'auditable_type' => User::class, 'auditable_id' => $user->id,
            'old_values' => $before, 'new_values' => null,
        ]);

        return back()->with('success', "Study leave removed for {$user->name}.");
    }

    /** Private S3 scan of the signed order, streamed through the app. */
    public function document(StudyLeavePeriod $period)
    {
        abort_unless($period->document_path && Storage::disk('s3')->exists($period->document_path), 404);

        // Always a download with a type derived from the stored extension, never inline.
        $mime = ['pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'png' => 'image/png'][pathinfo($period->document_path, PATHINFO_EXTENSION)] ?? 'application/octet-stream';

        return Storage::disk('s3')->download($period->document_path, $period->document_name, [
            'Content-Type'            => $mime,
            'X-Content-Type-Options'  => 'nosniff',
            'Content-Security-Policy' => 'sandbox',
        ]);
    }

    private function validated(Request $request): array
    {
        return $request->validate([
            'type'                 => 'required|in:full,partial',
            'basis'                => 'required|in:system,manual',
            'leave_application_id' => 'required_if:basis,system|nullable|integer',
            'date_from'            => 'required_if:basis,manual|nullable|date',
            'date_to'              => 'required_if:basis,manual|nullable|date|after_or_equal:date_from',
            'reference'            => 'nullable|string|max:255',
            'approving_authority'  => 'nullable|string|max:255',
            'approved_on'          => 'nullable|date',
            'remarks'              => 'nullable|string|max:500',
            'document_base64'      => 'nullable|string',
            'document_name'        => 'nullable|string|max:255',
        ]);
    }

    private function audit(string $action, User $user, ?array $before, StudyLeavePeriod $period): void
    {
        AuditLogger::log([
            'action' => $action, 'auditable_type' => User::class, 'auditable_id' => $user->id,
            'old_values' => $before,
            'new_values' => $period->only(['type', 'basis', 'date_from', 'date_to', 'reference', 'approving_authority', 'approved_on']),
        ]);
    }
}
