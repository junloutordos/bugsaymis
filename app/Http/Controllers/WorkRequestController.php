<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Inertia\Inertia;
use App\Models\WorkRequest;
use App\Services\NotificationService;
use App\Models\Building;
use App\Models\Room;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use App\Mail\WorkRequestCreatedMail;
use App\Mail\WorkRequestStatusMail;
use App\Mail\WorkRequestForAssignmentMail;
use App\Mail\WorkRequestAssignedMail;
use App\Mail\WorkRequestFADApprovalMail;
use App\Mail\WorkRequestDCApprovalMail;
use App\Mail\WorkRequestCompletedMail;
use App\Models\Division;
use App\Models\WorkRequestTrackingLog;
use App\Enums\ApprovalStep;
use App\Services\SnapshotService;
use App\Services\DigitalSignatureService;
use App\Http\Traits\SignsDocuments;

class WorkRequestController extends Controller
{
    use SignsDocuments;

    public function __construct(
        private SnapshotService         $snapshots,
        private DigitalSignatureService $sigService,
    )
    {
        // Segregation of duties: nobody acts as approver on their own request.
        $this->middleware('no-self-approval')->only(['approveByDivisionChief', 'approveInApp', 'declineInApp', 'approveByGSUHead', 'showGSUDeclineForm', 'submitGSUDecline', 'approveInAppGSU', 'declineInAppGSU', 'approveByFADChief', 'showFADDeclineForm', 'submitFADDecline', 'showDeclineForm', 'submitDecline', 'fadAction']);
    }
    public function index(Request $request)
    {
        $divisions = Building::select('id', 'name')->get();
        $offices = Room::select('id', 'name', 'building_id')->get();
        // only users with position containing 'Skilled' are available for assignment
        $users = User::select('id', 'name', 'position')
            ->where('position', 'like', '%Skilled%')
            ->get();

        // also expose under a clear key for the frontend
        $skilledUsers = $users;

        $user = Auth::user();
        $search = trim($request->input('search', ''));
        $perPage = \App\Support\PerPage::resolve(15, 100);
        $query = WorkRequest::with([
            'division',
            'office',
            'assignedUser',
            'requester',
            'actedBy',
            'preRepairInspection.inspector:id,name',
            'preRepairInspection.notedBy:id,name',
            'trackingLogs.user:id,name',
        ])->orderByDesc('created_at');

        $canViewAll = \App\Support\Rbac\RequestAccess::canViewAll($user, 'work');
        $scope      = $canViewAll && $request->input('scope') !== 'mine' ? 'all' : 'mine';

        if ($scope === 'mine') {
            $query->where('requester_id', $user->id);
        }

        $query->when($search !== '', fn ($q) => $q->where(function ($inner) use ($search) {
            $inner->where('id', 'like', "%{$search}%")
                ->orWhere('issue', 'like', "%{$search}%")
                ->orWhere('description', 'like', "%{$search}%")
                ->orWhere('status', 'like', "%{$search}%")
                ->orWhere('action_taken', 'like', "%{$search}%")
                ->orWhere('priority', 'like', "%{$search}%")
                ->orWhereDate('expected_completion_date', $search)
                ->orWhereDate('date_completed', $search)
                ->orWhereHas('requester', fn ($rq) => $rq->where('name', 'like', "%{$search}%"))
                ->orWhereHas('assignedUser', fn ($aq) => $aq->where('name', 'like', "%{$search}%"))
                ->orWhereHas('actedBy', fn ($uq) => $uq->where('name', 'like', "%{$search}%"));
        }));

        $workRequests = $query->paginate($perPage)->withQueryString();

        $isDivisionChief = $user->hasRole('DivisionChief');

        // Server-side check: does this user have any Completed (unrated) work requests?
        $hasPendingCsm = WorkRequest::where('requester_id', $user->id)
            ->where('status', 'Completed')
            ->exists();

        return Inertia::render('GeneralServices/WorkRequest', [
            'divisions'       => $divisions,
            'offices'         => $offices,
            'users'           => $users,
            'skilledUsers'    => $skilledUsers,
            'workRequests'    => $workRequests,
            'filters'         => ['search' => $search, 'per_page' => $perPage, 'scope' => $scope],
            'can'             => \App\Support\Rbac\RequestAccess::payload($user, 'work'),
            'isDivisionChief' => $isDivisionChief,
            'hasPendingCsm'   => $hasPendingCsm,
            'hasPin'          => ! empty($user->signature_pin),
            'signatureUri'    => $this->sigService->getSignatureDataUri($user),
        ]);
    }

    public function store(Request $request)
    {
        // Only accept fields intended at creation time. Assignment and completion
        // details are handled later by GSU Head, so they are not accepted here.
        $data = $request->validate([
            'issue' => 'required|string|max:255',
            'category' => 'nullable|string|in:Carpentry,Electrical,Plumbing,Aircon/HVAC,Painting,Welding,Grounds/Landscaping,Other',
            'description' => 'nullable|string',
            'priority' => 'nullable|string|in:Low,Normal,High',
            'location_division_id' => 'nullable|exists:buildings,id',
            'location_office_id' => 'nullable|exists:rooms,id',
            'expected_completion_date' => 'nullable|date',
        ]);

        $userId = Auth::id();

        $hasPendingCsm = WorkRequest::where('requester_id', $userId)
            ->where('status', 'Completed')
            ->exists();

        if ($hasPendingCsm) {
            return back()->withErrors(['issue' => 'Please rate your completed work request(s) before submitting a new one.']);
        }

        $data['requester_id'] = $userId;
        $data['status'] = 'Pending';
        $data['requires_pre_repair_inspection'] = true;

        // Approval order is Division Chief -> GSU Head -> FAD Chief. Resolve the
        // requester's Division Chief so the first approval request goes to them.
        $requester = User::find($userId);
        $dcId = $requester?->division_id
            ? Division::where('id', $requester->division_id)->value('division_chief_id')
            : null;
        if ($dcId && $requester) {
            $dcId = \App\Support\Rbac\RequestAccess::effectiveDivisionChiefId($requester, (int) $dcId) ?? $dcId;
        }
        if ($dcId) {
            $data['division_chief_id'] = $dcId;
        }

        $this->requirePin($request);

        $wr = WorkRequest::create($data);

        WorkRequestTrackingLog::create([
            'work_request_id' => $wr->id,
            'status' => 'Submitted',
            'remarks' => 'Work request submitted by requestor.',
            'updated_by' => $userId,
        ]);

        // Send the first approval request to the requester's Division Chief.
        try {
            $dc = $dcId ? User::find($dcId) : null;

            if (! $dc || ! $dc->email) {
                logger()->warning('No Division Chief found to notify for new work request', ['work_request_id' => $wr->id, 'requester_id' => $userId]);
            } else {
                $approveUrl = URL::signedRoute('work-requests.approve', ['workRequest' => $wr->id, 'chief' => $dc->id], now()->addDays(7));
                $declineUrl = URL::signedRoute('work-requests.decline', ['workRequest' => $wr->id, 'chief' => $dc->id], now()->addDays(7));
                Mail::to($dc->email)->queue(new WorkRequestDCApprovalMail($wr, $approveUrl, $declineUrl, $dc));
            }
        } catch (\Throwable $e) {
            logger()->error('Failed to send Division Chief work request email', ['error' => $e->getMessage(), 'work_request_id' => $wr->id]);
        }

        $this->performSign($request, WorkRequest::class, $wr->id,
            'submission',
            "Work Request #{$wr->id} — {$wr->issue}",
            WorkRequest::class . $wr->id . 'submission'
        );

        return redirect()->route('work-requests.index')->with('success', 'Work request created.');
    }

    /**
     * Approve work request via signed link from Division Chief
     */
    public function approveByDivisionChief(Request $request, WorkRequest $workRequest, $chief)
    {
        if ($workRequest->division_chief_id && (int) $workRequest->division_chief_id !== (int) $chief) {
            abort(403);
        }
        if ($workRequest->status === 'Approved' || $workRequest->status === 'Pending GSU Approval') {
            return view('work_request_approved', ['facilityRequest' => $workRequest, 'already' => true]);
        }
        // mark as approved by Division Chief but do NOT notify requester yet
        $workRequest->status = 'Pending GSU Approval';
        $workRequest->save();

        WorkRequestTrackingLog::create([
            'work_request_id' => $workRequest->id,
            'status' => 'Division Chief Approved',
            'remarks' => 'Approved via email link.',
            'updated_by' => $chief,
        ]);

        // Notify all GSU Head users to assign staff
        try {
            $gsuHeadRole2 = \App\Models\Role::where('name', 'GSU Head')->first();
            $gsuHeads = $gsuHeadRole2
                ? User::havingRoleId($gsuHeadRole2->id)->get()
                : collect();
            foreach ($gsuHeads as $gsu) {
                if ($gsu->email) {
                    Mail::to($gsu->email)->queue(new WorkRequestForAssignmentMail($workRequest, $chief));
                }
            }
        } catch (\Throwable $e) {
            logger()->error('Failed to send GSU Head notification', ['error' => $e->getMessage()]);
        }

        return view('work_request_approved', ['facilityRequest' => $workRequest, 'already' => false]);
    }

    // Authenticated in-app approval by logged-in Division Chief
    public function approveInApp(Request $request, WorkRequest $workRequest)
    {
        $user = $request->user();
        $authority = \App\Services\Delegation\ActingFor::approver($request);
        if (! $user || ! $authority->hasPermission('facilities.dc-approve')) abort(403);

        if ($workRequest->division_chief_id && (int) $workRequest->division_chief_id !== (int) $authority->id) abort(403);
        if (in_array($workRequest->status, ['Approved','Pending GSU Approval'])) return back()->with('success', 'Already processed');

        $this->requirePin($request);

        $workRequest->status = 'Pending GSU Approval';
        $workRequest->save();
        if ($workRequest->requester) { NotificationService::notifyUser($workRequest->requester, 'Work Request', "#{$workRequest->id}", 'Approved by Division Chief', route('work-requests.index')); }

        WorkRequestTrackingLog::create([
            'work_request_id' => $workRequest->id,
            'status' => 'Division Chief Approved',
            'remarks' => 'Approved by Division Chief.',
            'updated_by' => $user->id,
        ]);

        $this->snapshots->recordApproval(
            approvable: $workRequest,
            step:       ApprovalStep::REQ_DIVISION_CHIEF,
            sequence:   1,
            action:     'approved',
            approver:   $user,
        );

        try {
            $gsuHeadRole3 = \App\Models\Role::where('name', 'GSU Head')->first();
            $gsuHeads = $gsuHeadRole3
                ? User::havingRoleId($gsuHeadRole3->id)->get()
                : collect();
            foreach ($gsuHeads as $gsu) {
                if ($gsu->email) {
                    Mail::to($gsu->email)->queue(new WorkRequestForAssignmentMail($workRequest, $user->id));
                }
            }
        } catch (\Throwable $e) {
            logger()->error('Failed to send GSU Head notification', ['error' => $e->getMessage()]);
        }

        $this->performSign($request, WorkRequest::class, $workRequest->id,
            'dc_approval',
            "Work Request #{$workRequest->id} — {$workRequest->issue}",
            WorkRequest::class . $workRequest->id . 'dc_approval'
        );

        return back()->with('success', 'Work request approved for assignment.');
    }

    public function declineInApp(Request $request, WorkRequest $workRequest)
    {
        $user = $request->user();
        $authority = \App\Services\Delegation\ActingFor::approver($request);
        if (! $user || ! $authority->hasPermission('facilities.dc-approve')) abort(403);
        if ($workRequest->division_chief_id && (int) $workRequest->division_chief_id !== (int) $authority->id) abort(403);

        $data = $request->validate(['reason' => 'required|string|max:1000']);

        if (in_array($workRequest->status, ['Approved','Declined'])) return back()->with('success', 'Already processed');

        $workRequest->status = 'Declined';
        $workRequest->decline_reason = $data['reason'] ?? null;
        $workRequest->declined_at = now();
        $workRequest->save();

        WorkRequestTrackingLog::create([
            'work_request_id' => $workRequest->id,
            'status' => 'Declined',
            'remarks' => $data['reason'] ?? 'Declined by Division Chief.',
            'updated_by' => $user->id,
        ]);

        $this->snapshots->recordApproval(
            approvable: $workRequest,
            step:       ApprovalStep::REQ_DIVISION_CHIEF,
            sequence:   1,
            action:     'rejected',
            approver:   $user,
        );

        try {
            $requester = $workRequest->requester;
            if ($requester && $requester->email) {
                Mail::to($requester->email)->queue(new WorkRequestStatusMail($workRequest, 'Declined'));
            }
        } catch (\Throwable $e) {
            logger()->error('Failed to send work request declined notification', ['error' => $e->getMessage()]);
        }

        return back()->with('success', 'Work request declined.');
    }

    /**
     * Approve work request via signed link from GSU Head (first-level approver)
     */
    public function approveByGSUHead(Request $request, WorkRequest $workRequest, $gsu)
    {
        abort_unless((int) $gsu === (int) Auth::id(), 403, 'This approval link was sent to someone else.');

        // basic check: if already acted upon, show already page
        if (in_array($workRequest->status, ['GSU Approved','FAD Approved','Approved','Pending FAD Approval','Declined'])) {
            return view('work_request_approved', ['facilityRequest' => $workRequest, 'already' => true]);
        }

        // Approval order is Division Chief -> GSU Head -> FAD Chief. Requests
        // created before this ordering was enforced have no division_chief_id
        // and skip straight from Pending, preserving their original behavior.
        if ($workRequest->division_chief_id && $workRequest->status !== 'Pending GSU Approval') {
            return view('work_request_approved', [
                'facilityRequest' => $workRequest,
                'blocked' => true,
                'blockedReason' => 'This work request is awaiting Division Chief approval before GSU Head can act.',
            ]);
        }

        // if an assigned_user_id was provided in the signed link, persist it
        $assigned = $request->query('assigned_user_id');
        if ($assigned) {
            $workRequest->assigned_user_id = $assigned;
        }

        if ($workRequest->requires_pre_repair_inspection && $workRequest->assigned_user_id && ! $workRequest->preRepairInspection) {
            \App\Models\WorkRequestPreRepairInspection::create([
                'work_request_id' => $workRequest->id,
                'inspector_id' => $workRequest->assigned_user_id,
                'status' => 'draft',
                'asset_type' => 'building_facility',
                'building_facility' => $workRequest->division?->name,
                'location' => collect([$workRequest->division?->name, $workRequest->office?->name])->filter()->implode(' / '),
                'description' => $workRequest->description,
                'location_of_defect' => collect([$workRequest->division?->name, $workRequest->office?->name])->filter()->implode(' / '),
            ]);
        }

        // mark as GSU Approved
        $workRequest->status = 'GSU Approved';
        // record who acted (for audit/notifications)
        $workRequest->acted_by_id = $gsu;
        $workRequest->save();

        WorkRequestTrackingLog::create([
            'work_request_id' => $workRequest->id,
            'status' => 'GSU Approved',
            'remarks' => 'Approved via email link.',
            'updated_by' => $gsu,
        ]);

        if ($approver = User::find($gsu)) {
            $this->snapshots->recordApproval(
                approvable: $workRequest,
                step:       ApprovalStep::REQ_GSU,
                sequence:   2,
                action:     'approved',
                approver:   $approver,
            );
        }

        logger()->info('WorkRequest approved by GSU Head', ['work_request_id' => $workRequest->id, 'gsu_id' => $gsu]);

        // Notify FAD Chiefs for next-level approval
        try {
            $fadChiefs = User::select('id','email','position')
                        ->where('position', 'like', '%FAD%')
                        ->get();
            foreach ($fadChiefs as $fad) {
                if (! $fad->email) continue;
                $approveUrl = URL::signedRoute('work-requests.fad.approve', ['workRequest' => $workRequest->id, 'chief' => $fad->id], now()->addDays(7));
                $declineUrl = URL::signedRoute('work-requests.fad.decline', ['workRequest' => $workRequest->id, 'chief' => $fad->id], now()->addDays(7));
                Mail::to($fad->email)->queue(new \App\Mail\WorkRequestFADApprovalMail($workRequest, $approveUrl, $declineUrl, $fad));
            }
        } catch (\Throwable $e) {
            logger()->error('Failed to notify FAD Chiefs after GSU approval', ['error' => $e->getMessage(), 'work_request_id' => $workRequest->id]);
        }

        return view('work_request_approved', ['facilityRequest' => $workRequest, 'already' => false]);
    }

    /**
     * Show decline form for GSU Head (signed link)
     */
    public function showGSUDeclineForm(Request $request, WorkRequest $workRequest, $gsu)
    {
        abort_unless((int) $gsu === (int) Auth::id(), 403, 'This approval link was sent to someone else.');

        if (in_array($workRequest->status, ['GSU Approved','FAD Approved','Approved','Declined','Pending GSU Approval'])) {
            return view('work_request_approved', ['facilityRequest' => $workRequest, 'already' => true]);
        }

        $postAction = route('work-requests.gsu.decline.submit', ['workRequest' => $workRequest->id, 'gsu' => $gsu])
            . '?' . $request->getQueryString();

        return view('facility_request_decline', ['facilityRequest' => $workRequest, 'postAction' => $postAction]);
    }

    /**
     * Submit decline by GSU Head
     */
    public function submitGSUDecline(Request $request, WorkRequest $workRequest, $gsu)
    {
        abort_unless((int) $gsu === (int) Auth::id(), 403, 'This approval link was sent to someone else.');

        $request->validate([
            'reason' => 'required|string|max:1000',
        ]);

        if (in_array($workRequest->status, ['GSU Approved','FAD Approved','Approved','Declined','Pending GSU Approval'])) {
            $reason = $workRequest->decline_reason ?? '—';
            return view('work_request_declined', ['facilityRequest' => $workRequest, 'reason' => $reason]);
        }

        $workRequest->status = 'Declined';
        $workRequest->decline_reason = $request->input('reason');
        $workRequest->declined_at = now();
        $workRequest->acted_by_id = $gsu;
        $workRequest->save();

        WorkRequestTrackingLog::create([
            'work_request_id' => $workRequest->id,
            'status' => 'Declined',
            'remarks' => $workRequest->decline_reason,
            'updated_by' => $gsu,
        ]);

        logger()->info('WorkRequest declined by GSU Head', ['work_request_id' => $workRequest->id, 'gsu_id' => $gsu, 'reason' => $workRequest->decline_reason]);

        // Notify requester that GSU Head declined
        try {
            $requesterEmail = $workRequest->requester?->email ?? null;
            $approverName = null;
            if ($gsu) {
                $u = \App\Models\User::find($gsu);
                $approverName = $u?->name ?? null;
            }
            if ($requesterEmail) {
                \Mail::to($requesterEmail)->queue(new \App\Mail\WorkRequestStatusMail($workRequest, 'Declined', $workRequest->decline_reason ?? null, $approverName));
            }
        } catch (\Throwable $e) {
            logger()->error('Failed to notify requester after GSU decline', ['error' => $e->getMessage(), 'work_request_id' => $workRequest->id]);
        }

        return view('work_request_declined', ['facilityRequest' => $workRequest, 'reason' => $workRequest->decline_reason]);
    }

    // Authenticated in-app approval by logged-in GSU Head
    public function approveInAppGSU(Request $request, WorkRequest $workRequest)
    {
        $user = $request->user();
        $authority = \App\Services\Delegation\ActingFor::approver($request);
        if (! $user || (! $authority->hasRole('GSU Head') && ! $authority->hasRole('Administrator'))) abort(403);

        if (in_array($workRequest->status, ['GSU Approved', 'FAD Approved', 'Approved', 'Pending FAD Approval', 'Declined'])) {
            return back()->with('success', 'Already processed.');
        }

        // Approval order is Division Chief -> GSU Head -> FAD Chief.
        if ($workRequest->division_chief_id && $workRequest->status !== 'Pending GSU Approval') {
            return back()->withErrors(['action' => 'This work request is awaiting Division Chief approval before GSU Head can act.']);
        }

        $workRequest->status = 'GSU Approved';
        $workRequest->acted_by_id = $user->id;
        $workRequest->save();

        WorkRequestTrackingLog::create([
            'work_request_id' => $workRequest->id,
            'status' => 'GSU Approved',
            'remarks' => 'Approved by GSU Head.',
            'updated_by' => $user->id,
        ]);

        $this->snapshots->recordApproval(
            approvable: $workRequest,
            step:       ApprovalStep::REQ_GSU,
            sequence:   2,
            action:     'approved',
            approver:   $user,
        );

        logger()->info('WorkRequest approved by GSU Head (in-app)', ['work_request_id' => $workRequest->id, 'gsu_id' => $user->id]);

        try {
            $fadChiefs = User::select('id', 'email', 'position')
                        ->where('position', 'like', '%FAD%')
                        ->get();
            foreach ($fadChiefs as $fad) {
                if (! $fad->email) continue;
                $approveUrl = URL::signedRoute('work-requests.fad.approve', ['workRequest' => $workRequest->id, 'chief' => $fad->id], now()->addDays(7));
                $declineUrl = URL::signedRoute('work-requests.fad.decline', ['workRequest' => $workRequest->id, 'chief' => $fad->id], now()->addDays(7));
                Mail::to($fad->email)->queue(new WorkRequestFADApprovalMail($workRequest, $approveUrl, $declineUrl, $fad));
            }
        } catch (\Throwable $e) {
            logger()->error('Failed to notify FAD Chiefs after GSU approval', ['error' => $e->getMessage(), 'work_request_id' => $workRequest->id]);
        }

        return back()->with('success', 'Work request approved by GSU Head.');
    }

    public function declineInAppGSU(Request $request, WorkRequest $workRequest)
    {
        $user = $request->user();
        if (! $user || (! $user->hasRole('GSU Head') && ! $user->hasRole('Administrator'))) abort(403);

        $data = $request->validate(['reason' => 'required|string|max:1000']);

        if (in_array($workRequest->status, ['GSU Approved', 'FAD Approved', 'Approved', 'Pending FAD Approval', 'Declined'])) {
            return back()->with('success', 'Already processed.');
        }

        $workRequest->status = 'Declined';
        $workRequest->decline_reason = $data['reason'];
        $workRequest->declined_at = now();
        $workRequest->acted_by_id = $user->id;
        $workRequest->save();

        WorkRequestTrackingLog::create([
            'work_request_id' => $workRequest->id,
            'status' => 'Declined',
            'remarks' => $data['reason'],
            'updated_by' => $user->id,
        ]);

        $this->snapshots->recordApproval(
            approvable: $workRequest,
            step:       ApprovalStep::REQ_GSU,
            sequence:   2,
            action:     'rejected',
            approver:   $user,
        );

        logger()->info('WorkRequest declined by GSU Head (in-app)', ['work_request_id' => $workRequest->id, 'gsu_id' => $user->id, 'reason' => $data['reason']]);

        try {
            $requesterEmail = $workRequest->requester?->email ?? null;
            if ($requesterEmail) {
                Mail::to($requesterEmail)->queue(new WorkRequestStatusMail($workRequest, 'Declined', $data['reason'], $user->name));
            }
        } catch (\Throwable $e) {
            logger()->error('Failed to send work request declined notification', ['error' => $e->getMessage()]);
        }

        return back()->with('success', 'Work request declined.');
    }

    // FAD approval handlers (signed)
    public function approveByFADChief(Request $request, WorkRequest $workRequest, $chief)
    {
        if (in_array($workRequest->status, ['FAD Approved', 'Approved', 'Declined'])) {
            return view('work_request_approved', ['facilityRequest' => $workRequest, 'already' => true]);
        }

        // Approval order is Division Chief -> GSU Head -> FAD Chief.
        if (! in_array($workRequest->status, ['GSU Approved', 'Pending FAD Approval'])) {
            return view('work_request_approved', [
                'facilityRequest' => $workRequest,
                'blocked' => true,
                'blockedReason' => 'This work request is awaiting Division Chief and GSU Head approval before FAD Chief can act.',
            ]);
        }

        $workRequest->status = 'FAD Approved';
        $workRequest->save();

        WorkRequestTrackingLog::create([
            'work_request_id' => $workRequest->id,
            'status' => 'FAD Approved',
            'remarks' => 'Approved via email link.',
            'updated_by' => $chief,
        ]);

        if ($approver = User::find($chief)) {
            $this->snapshots->recordApproval(
                approvable: $workRequest,
                step:       ApprovalStep::REQ_FAD,
                sequence:   3,
                action:     'approved',
                approver:   $approver,
            );
        }

        logger()->info('WorkRequest approved by FAD Chief', ['work_request_id' => $workRequest->id, 'fad_id' => $chief]);

        // Notify requester about FAD approval
        try {
            $requesterEmail = $workRequest->requester?->email ?? null;
            $approverName = null;
            if ($chief) {
                $u = \App\Models\User::find($chief);
                $approverName = $u?->name ?? null;
            }
            if ($requesterEmail) {
                \Mail::to($requesterEmail)->queue(new WorkRequestStatusMail($workRequest, 'FAD Approved', null, $approverName));
            }

            // Also notify the GSU Head who acted earlier (if any)
            if (! empty($workRequest->acted_by_id)) {
                $gsu = \App\Models\User::find($workRequest->acted_by_id);
                if ($gsu && $gsu->email) {
                    \Mail::to($gsu->email)->queue(new WorkRequestStatusMail($workRequest, 'FAD Approved', null, $approverName));
                }
            }
        } catch (\Throwable $e) {
            logger()->error('Failed to send work request FAD approved notification', ['error' => $e->getMessage()]);
        }

        return view('work_request_approved', ['facilityRequest' => $workRequest, 'already' => false]);
    }

    public function showFADDeclineForm(Request $request, WorkRequest $workRequest, $chief)
    {
        if ($workRequest->status === 'FAD Approved') {
            return view('work_request_approved', ['facilityRequest' => $workRequest, 'already' => true]);
        }

        $postAction = route('work-requests.fad.decline.submit', ['workRequest' => $workRequest->id, 'chief' => $chief])
            . '?' . $request->getQueryString();

        return view('facility_request_decline', ['facilityRequest' => $workRequest, 'postAction' => $postAction]);
    }

    public function submitFADDecline(Request $request, WorkRequest $workRequest, $chief)
    {
        $request->validate([
            'reason' => 'required|string|max:1000',
        ]);

        $workRequest->status = 'Declined';
        $workRequest->decline_reason = $request->input('reason');
        $workRequest->declined_at = now();
        $workRequest->save();

        WorkRequestTrackingLog::create([
            'work_request_id' => $workRequest->id,
            'status' => 'Declined',
            'remarks' => $workRequest->decline_reason,
            'updated_by' => $chief,
        ]);

        logger()->info('WorkRequest declined by FAD Chief', ['work_request_id' => $workRequest->id, 'fad_id' => $chief, 'reason' => $workRequest->decline_reason]);

        // Notify requester via email (declined by FAD Chief)
        try {
            $requesterEmail = $workRequest->requester?->email ?? null;
            $approverName = null;
            if ($chief) {
                $u = \App\Models\User::find($chief);
                $approverName = $u?->name ?? null;
            }

            if ($requesterEmail) {
                \Mail::to($requesterEmail)->queue(new WorkRequestStatusMail($workRequest, 'Declined', $workRequest->decline_reason ?? null, $approverName));
            }

            // Also notify the GSU Head who acted earlier (if any)
            if (! empty($workRequest->acted_by_id)) {
                $gsu = \App\Models\User::find($workRequest->acted_by_id);
                if ($gsu && $gsu->email) {
                    \Mail::to($gsu->email)->queue(new WorkRequestStatusMail($workRequest, 'Declined', $workRequest->decline_reason ?? null, $approverName));
                }
            }
        } catch (\Throwable $e) {
            logger()->error('Failed to send work request declined notification', ['error' => $e->getMessage()]);
        }

        return view('work_request_declined', ['facilityRequest' => $workRequest, 'reason' => $workRequest->decline_reason]);
    }

    public function showDeclineForm(Request $request, WorkRequest $workRequest, $chief)
    {
        if ($workRequest->division_chief_id && (int) $workRequest->division_chief_id !== (int) $chief) {
            abort(403);
        }

        if ($workRequest->status === 'Approved') {
            return view('work_request_approved', ['facilityRequest' => $workRequest, 'already' => true]);
        }

        $postAction = route('work-requests.decline.submit', ['workRequest' => $workRequest->id, 'chief' => $chief])
            . '?' . $request->getQueryString();

        return view('facility_request_decline', ['facilityRequest' => $workRequest, 'postAction' => $postAction]);
    }

    public function submitDecline(Request $request, WorkRequest $workRequest, $chief)
    {
        if ($workRequest->division_chief_id && (int) $workRequest->division_chief_id !== (int) $chief) {
            abort(403);
        }

        $request->validate([
            'reason' => 'required|string|max:1000',
        ]);

        if (in_array($workRequest->status, ['Approved','Declined'])) {
            $reason = $workRequest->decline_reason ?? '—';
            return view('work_request_declined', ['facilityRequest' => $workRequest, 'reason' => $reason]);
        }

        $workRequest->status = 'Declined';
        $workRequest->decline_reason = $request->input('reason');
        $workRequest->declined_at = now();
        $workRequest->save();

        WorkRequestTrackingLog::create([
            'work_request_id' => $workRequest->id,
            'status' => 'Declined',
            'remarks' => $workRequest->decline_reason,
            'updated_by' => $chief,
        ]);

        // Notify requester via email (declined by Division Chief)
        try {
            $requesterEmail = $workRequest->requester?->email ?? null;
            $approverName = null;
            if ($chief) {
                $u = \App\Models\User::find($chief);
                $approverName = $u?->name ?? null;
            } elseif ($workRequest->division_chief_id) {
                $u = \App\Models\User::find($workRequest->division_chief_id);
                $approverName = $u?->name ?? null;
            }

            if ($requesterEmail) {
                \Mail::to($requesterEmail)->queue(new WorkRequestStatusMail($workRequest, 'Declined', $workRequest->decline_reason ?? null, $approverName));
            }
        } catch (\Throwable $e) {
            logger()->error('Failed to send work request declined notification', ['error' => $e->getMessage()]);
        }

        return view('work_request_declined', ['facilityRequest' => $workRequest, 'reason' => $workRequest->decline_reason]);
    }


    public function fadAction(Request $request, WorkRequest $workRequest)
    {
        $user = $request->user();
        $authority = \App\Services\Delegation\ActingFor::approver($request);
        $isFAD = str_contains($authority->position ?? '', 'FAD') || $authority->hasRole('FAD Chief') || $authority->hasRole('Administrator');
        if (! $isFAD) abort(403);

        $request->validate(['action' => 'required|in:approve,reject']);

        if (in_array($workRequest->status, ['FAD Approved', 'Approved', 'Declined'])) {
            return back()->with('success', 'Already processed.');
        }

        // Approval order is Division Chief -> GSU Head -> FAD Chief.
        if ($request->action === 'approve' && ! in_array($workRequest->status, ['GSU Approved', 'Pending FAD Approval'])) {
            return back()->withErrors(['action' => 'This work request is awaiting Division Chief and GSU Head approval before FAD Chief can act.']);
        }

        if ($request->action === 'approve') {
            $this->requirePin($request);

            $workRequest->update(['status' => 'FAD Approved']);
            if ($workRequest->requester) { NotificationService::notifyUser($workRequest->requester, 'Work Request', "#{$workRequest->id}", 'Approved by FAD', route('work-requests.index')); }

            WorkRequestTrackingLog::create([
                'work_request_id' => $workRequest->id,
                'status' => 'FAD Approved',
                'remarks' => 'Approved by FAD Chief.',
                'updated_by' => $user->id,
            ]);

            $this->performSign($request, WorkRequest::class, $workRequest->id,
                'fad_approval',
                "Work Request #{$workRequest->id} — {$workRequest->issue}",
                WorkRequest::class . $workRequest->id . 'fad_approval'
            );

            try {
                $requesterEmail = $workRequest->requester?->email ?? null;
                if ($requesterEmail) {
                    Mail::to($requesterEmail)->queue(new WorkRequestStatusMail($workRequest, 'FAD Approved', null, $user->name));
                }
            } catch (\Throwable $e) {
                logger()->error('Work request FAD approved email failed', ['error' => $e->getMessage()]);
            }
        } else {
            $workRequest->update(['status' => 'Declined', 'decline_reason' => 'Declined by FAD Chief.', 'declined_at' => now()]);

            WorkRequestTrackingLog::create([
                'work_request_id' => $workRequest->id,
                'status' => 'Declined',
                'remarks' => 'Declined by FAD Chief.',
                'updated_by' => $user->id,
            ]);

            try {
                $requesterEmail = $workRequest->requester?->email ?? null;
                if ($requesterEmail) {
                    Mail::to($requesterEmail)->queue(new WorkRequestStatusMail($workRequest, 'Declined', 'Declined by FAD Chief.', $user->name));
                }
            } catch (\Throwable $e) {
                logger()->error('Work request FAD declined email failed', ['error' => $e->getMessage()]);
            }
        }

        return back()->with('success', 'FAD action recorded.');
    }

    public function update(Request $request, WorkRequest $workRequest)
    {
        // Editing/assigning is a GSU Head / Administrator action; requesters never edit a filed request.
        abort_unless($request->user()->hasPermission('facilities.manage'), 403);

        $data = $request->validate([
            'issue' => 'required|string|max:255',
            'category' => 'required_with:assigned_user_id|nullable|string|in:Carpentry,Electrical,Plumbing,Aircon/HVAC,Painting,Welding,Grounds/Landscaping,Other',
            'description' => 'nullable|string',
            'priority' => 'nullable|string|in:Low,Normal,High',
            'location_division_id' => 'nullable|exists:buildings,id',
            'location_office_id' => 'nullable|exists:rooms,id',
            'assigned_user_id' => 'nullable|exists:users,id',
            'acted_by_id' => 'nullable|exists:users,id',
            'expected_completion_date' => 'nullable|date',
            'action_taken' => 'nullable|string',
            'date_completed' => 'nullable|date',
            'status' => 'nullable|string',
        ], [
            'category.required_with' => 'Please select a work category when assigning personnel.',
        ]);

        // Status moves only through the approval/completion actions; only an Administrator may override it here.
        if (! $request->user()->isSuperAdmin()) {
            unset($data['status']);
        }

        // detect assignment change
        $previousAssigned = $workRequest->assigned_user_id;
        $newlyAssigning = empty($previousAssigned) && ! empty($data['assigned_user_id'] ?? null);

        // Approval order is Division Chief -> GSU Head -> FAD Chief. Requests
        // created before this ordering was enforced have no division_chief_id
        // and keep their original behavior (assignment allowed from Pending).
        if ($newlyAssigning && $workRequest->division_chief_id && $workRequest->status !== 'Pending GSU Approval') {
            return back()->withErrors(['assigned_user_id' => 'This work request is awaiting Division Chief approval before staff can be assigned.']);
        }

        $workRequest->update($data);

        // if newly assigned, notify assigned staff and send to FAD Chief for approval
        if (empty($previousAssigned) && ! empty($workRequest->assigned_user_id)) {
            try {
                // notify assigned staff
                $assigned = \App\Models\User::find($workRequest->assigned_user_id);
                if ($assigned && $assigned->email) {
                    Mail::to($assigned->email)->queue(new WorkRequestAssignedMail($workRequest));
                }

                WorkRequestTrackingLog::create([
                    'work_request_id' => $workRequest->id,
                    'status' => 'Assigned',
                    'remarks' => $assigned ? "Assigned to {$assigned->name}." : 'Personnel assigned.',
                    'updated_by' => Auth::id(),
                ]);

                if ($workRequest->requires_pre_repair_inspection && ! $workRequest->preRepairInspection) {
                    \App\Models\WorkRequestPreRepairInspection::create([
                        'work_request_id' => $workRequest->id,
                        'inspector_id' => $workRequest->assigned_user_id,
                        'status' => 'draft',
                        'asset_type' => 'building_facility',
                        'building_facility' => $workRequest->division?->name,
                        'location' => collect([$workRequest->division?->name, $workRequest->office?->name])->filter()->implode(' / '),
                        'description' => $workRequest->description,
                        'location_of_defect' => collect([$workRequest->division?->name, $workRequest->office?->name])->filter()->implode(' / '),
                    ]);
                }

                // set status to pending FAD approval
                $workRequest->status = 'Pending FAD Approval';
                $workRequest->save();

                // notify FAD Chiefs (match by position) with signed approve/decline links
                $fadChiefs = User::select('id','email','position')
                            ->where('position', 'like', '%FAD%')
                            ->get();
                foreach ($fadChiefs as $fad) {
                    if (! $fad->email) continue;
                    $approveUrl = URL::signedRoute('work-requests.fad.approve', ['workRequest' => $workRequest->id, 'chief' => $fad->id], now()->addDays(7));
                    $declineUrl = URL::signedRoute('work-requests.fad.decline', ['workRequest' => $workRequest->id, 'chief' => $fad->id], now()->addDays(7));
                    Mail::to($fad->email)->queue(new WorkRequestFADApprovalMail($workRequest, $approveUrl, $declineUrl, $fad));
                }
            } catch (\Throwable $e) {
                logger()->error('Failed during post-assignment notifications', ['error' => $e->getMessage()]);
            }
        }

        return redirect()->route('work-requests.index')->with('success', 'Work request updated.');
    }

    public function destroy(Request $request, WorkRequest $workRequest)
    {
        abort_unless($request->user()->isSuperAdmin(), 403);

        $workRequest->delete();
        return redirect()->route('work-requests.index')->with('success', 'Work request deleted.');
    }

    /**
     * Post an interim progress update (GSU Head / Administrator) without marking
     * the work request completed — lets the requestor see progress while work
     * is still ongoing. Does not touch status, action_taken, or date_completed.
     */
    public function updateNote(Request $request, WorkRequest $workRequest)
    {
        // Authorization enforced by route middleware (permission:facilities.manage)
        $data = $request->validate([
            'remarks' => 'required|string|max:2000',
        ]);

        WorkRequestTrackingLog::create([
            'work_request_id' => $workRequest->id,
            'status' => 'Update',
            'remarks' => $data['remarks'],
            'updated_by' => Auth::id(),
        ]);

        // Notify the requester of the progress update
        try {
            $requesterEmail = $workRequest->requester?->email ?? null;
            if ($requesterEmail) {
                Mail::to($requesterEmail)->queue(new WorkRequestStatusMail($workRequest, 'Update', $data['remarks'], Auth::user()->name));
            }
        } catch (\Throwable $e) {
            logger()->error('Failed to send work request progress update email', ['error' => $e->getMessage()]);
        }

        return back()->with('success', 'Progress update added.');
    }

    /**
     * Mark a work request as completed with details provided by GSU Head or Administrator.
     */
    public function complete(Request $request, WorkRequest $workRequest)
    {
        // Authorization enforced by route middleware (role:Administrator|GSU Head)
        $workRequest->loadMissing('preRepairInspection');

        if (
            $workRequest->requires_pre_repair_inspection
            && $workRequest->preRepairInspection?->status !== 'noted'
        ) {
            return back()->withErrors([
                'inspection' => 'A noted Pre-Repair Inspection Report is required before marking this work request completed.',
            ]);
        }

        $data = $request->validate([
            'acted_by_id' => 'nullable|exists:users,id',
            'action_taken' => 'required|string|max:2000',
            'date_completed' => 'required|date',
        ]);

        $workRequest->acted_by_id = $data['acted_by_id'] ?? Auth::id();
        $workRequest->action_taken = $data['action_taken'];
        $workRequest->date_completed = $data['date_completed'];
        $workRequest->status = 'Completed';
        $workRequest->save();

        WorkRequestTrackingLog::create([
            'work_request_id' => $workRequest->id,
            'status' => 'Completed',
            'remarks' => $data['action_taken'],
            'updated_by' => $workRequest->acted_by_id,
        ]);

        // Notify the requester
        try {
            $requesterEmail = $workRequest->requester?->email ?? null;
            if ($requesterEmail) {
                Mail::to($requesterEmail)->queue(new WorkRequestCompletedMail($workRequest));
            }
        } catch (\Throwable $e) {
            logger()->error('Failed to send work request completion email', ['error' => $e->getMessage()]);
        }

        return redirect()->route('work-requests.index')->with('success', 'Work request marked as completed.');
    }

    /**
     * Work Request Form (QMS GSM-09) as PDF.
     */
    public function print(WorkRequest $workRequest)
    {
        $pdf = app(\App\Services\GsuFormPdfService::class);

        $workRequest->load(['division', 'office', 'requester', 'actedBy', 'trackingLogs.user']);
        $sigs  = $this->loadSigsForPrint(WorkRequest::class, $workRequest->id);
        $marks = $pdf->approvalMarks($sigs, $workRequest->status);
        $done  = in_array($workRequest->status, ['Completed', 'Rated'], true);

        // Section B "Received by FAD Representative" = the GSU Head who received/approved the request.
        $gsuLog = $workRequest->trackingLogs->firstWhere('status', 'GSU Approved');
        $fadLog = $workRequest->trackingLogs->firstWhere('status', 'FAD Approved');

        $fmt   = fn ($d) => \App\Support\GsuFormUi::date($d);
        $where = collect([$workRequest->division?->name, $workRequest->office?->name])->filter()->implode(' / ');

        $verifyUrl = route('document.verify.doc', ['type' => 'work-request', 'id' => $workRequest->id]);
        \App\Services\Signature\SignedPdfRegistry::tagDocument('work-request', $workRequest->id);

        return $pdf->stream('gsu-forms.work-request', [
            'request'      => $workRequest,
            'no'           => $workRequest->id,
            'date'         => $fmt($workRequest->created_at),
            'where'        => $where,
            'expected'     => $fmt($workRequest->expected_completion_date),
            'reqSig'       => $pdf->signer($sigs, 'submission', $workRequest->requester, true),
            'receivedSig'  => $pdf->signer([], 'gsu', $gsuLog?->user, (bool) $gsuLog),
            'receivedDate' => $fmt($gsuLog?->created_at),
            'fadSig'       => $pdf->signer($sigs, 'fad_approval', $pdf->fadChief(), $marks['fad_approved']),
            'fadDate'      => $fmt(isset($sigs['fad_approval']) ? $sigs['fad_approval']['signed_at'] : $fadLog?->created_at),
            'actedSig'     => $pdf->signer([], 'acted', $workRequest->actedBy, $done),
            'actedDate'    => $fmt($workRequest->date_completed),
            'endUserSig'   => $pdf->signer([], 'end_user', $workRequest->requester, $done),
            'endUserDate'  => $done ? $fmt($workRequest->date_completed) : '',
            'remarks'      => ['completed' => $done, 'cannot' => false],
            'footer'       => $pdf->footer(WorkRequest::class, $workRequest->id, $verifyUrl),
        ], 'Work Request Form ' . $workRequest->id, 'WorkRequest_' . $workRequest->id . '.pdf', 'Letter');
    }
}
