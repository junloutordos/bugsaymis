<?php

namespace App\Http\Controllers\Delegation;

use App\Http\Controllers\Controller;
use App\Models\DelegationRequest;
use App\Models\User;
use App\Services\Delegation\ApproverEligibility;
use App\Services\Delegation\DelegationRequestPresenter;
use App\Services\Delegation\DelegationRequestService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Delegation of Authority — approvers file, delegates accept, Administrators decide. Logic lives in the services. */
class DelegationRequestController extends Controller
{
    public function __construct(
        private DelegationRequestService $service,
        private DelegationRequestPresenter $presenter,
        private ApproverEligibility $eligibility,
    ) {}

    public function index(Request $request): Response
    {
        $user = $this->employee($request);
        $canOthers = $user->hasPermission('delegation.request.file_for_others');

        $outgoing = DelegationRequest::where(fn ($q) => $q->where('delegator_id', $user->id)->orWhere('filed_by', $user->id))
            ->latest('id')->limit(100)->get();
        $incoming = DelegationRequest::where('delegate_id', $user->id)->latest('id')->limit(100)->get();

        $delegatorIds = $canOthers ? $this->eligibility->approverIds() : ($this->eligibility->isApprover($user) ? [$user->id] : []);

        return Inertia::render('Delegation/Index', [
            'outgoing'           => $outgoing->map(fn ($r) => $this->presenter->request($r))->all(),
            'incoming'           => $incoming->map(fn ($r) => $this->presenter->request($r))->all(),
            'eligibleDelegators' => User::whereIn('id', $delegatorIds)->orderBy('name')->get(['id', 'name', 'position'])
                ->map(fn ($u) => ['id' => $u->id, 'name' => $u->name, 'position' => $u->position])->all(),
            'canFileForOthers'   => $canOthers,
            // Flows whose approvals honour a delegation (config/delegation.php), in plain words.
            'modulesHonoured'    => collect(config('delegation.honoured_types', []))
                ->map(fn ($t) => config('delegation.type_labels.'.$t, $t))->values()->all(),
            'isAdministrator'    => $user->isSuperAdmin(),
        ]);
    }

    public function show(Request $request, DelegationRequest $delegationRequest): Response
    {
        $user = $this->employee($request);
        $r = $delegationRequest;
        abort_unless($this->isParty($user, $r), 403);

        $status = $r->status;

        return Inertia::render('Delegation/Show', [
            'request' => $this->presenter->request($r),
            'events'  => $this->presenter->events($r),
            'ledger'  => $this->presenter->ledger($r),
            'can'     => [
                'respond' => $user->id === $r->delegate_id && $status === DelegationRequest::STATUS_PENDING_ACCEPTANCE,
                'cancel'  => in_array($status, [DelegationRequest::STATUS_PENDING_ACCEPTANCE, DelegationRequest::STATUS_PENDING_REVIEW, DelegationRequest::STATUS_RETURNED], true)
                    && ($user->isSuperAdmin() || in_array($user->id, [$r->filed_by, $r->delegator_id], true)),
                'decide'  => $user->isSuperAdmin() && $status === DelegationRequest::STATUS_PENDING_REVIEW,
                'revoke'  => $user->isSuperAdmin() && $status === DelegationRequest::STATUS_APPROVED,
            ],
        ]);
    }

    /** GET /delegation/requests/{id}/export/{format} — the record with its audit trail, as PDF or Excel. */
    public function export(Request $request, DelegationRequest $delegationRequest, string $format, \App\Services\Delegation\DelegationReportExporter $exporter)
    {
        abort_unless(in_array($format, ['pdf', 'xlsx'], true), 404);
        abort_unless($this->isParty($this->employee($request), $delegationRequest), 403);

        $name = $delegationRequest->request_no.'.'.$format;
        $isPdf = $format === 'pdf';

        return response($isPdf ? $exporter->pdf($delegationRequest) : $exporter->xlsx($delegationRequest), 200, [
            'Content-Type' => $isPdf ? 'application/pdf' : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="'.$name.'"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $user = $this->employee($request);
        $data = $request->validate([
            'delegator_id'    => 'required|integer|exists:users,id',
            'delegate_id'     => 'required|integer|exists:users,id',
            'starts_on'       => 'required|date',
            'ends_on'         => 'required|date',
            'reason'          => 'nullable|string|max:500',
            'pause_delegator' => 'sometimes|boolean',
            'so'              => 'required|array',
            'so.source'       => 'required|in:issuance,upload',
            'so.issuance_id'  => 'required_if:so.source,issuance|nullable|integer',
            'so.number'       => 'nullable|string|max:100',
            'so.date'         => 'nullable|date',
            'so.file'         => 'nullable|string',
            'so.filename'     => 'nullable|string|max:255',
        ]);

        $r = $this->service->file(
            $user, User::findOrFail($data['delegator_id']), User::findOrFail($data['delegate_id']),
            $data['starts_on'], $data['ends_on'], $data['reason'] ?? null, (bool) ($data['pause_delegator'] ?? false), $data['so'],
        );

        return $this->done('Delegation request filed. The delegate has been asked to accept it.', $r, 201);
    }

    public function respond(Request $request, DelegationRequest $delegationRequest): JsonResponse
    {
        $data = $request->validate(['accept' => 'required|boolean', 'note' => 'nullable|string|max:500']);

        $r = $this->service->respond($this->employee($request), $delegationRequest, (bool) $data['accept'], $data['note'] ?? null);

        return $this->done($data['accept'] ? 'Accepted. The Administrator will review the request.' : 'Declined.', $r);
    }

    public function cancel(Request $request, DelegationRequest $delegationRequest): JsonResponse
    {
        return $this->done('Request cancelled.', $this->service->cancel($this->employee($request), $delegationRequest));
    }

    public function approve(Request $request, DelegationRequest $delegationRequest): JsonResponse
    {
        $admin = $this->administrator($request);
        $data = $request->validate(['note' => 'nullable|string|max:500']);
        $this->service->approve($admin, $delegationRequest, $data['note'] ?? null);

        return $this->done('Approved. The delegation is now in force for the dates on the Special Order.', $delegationRequest->fresh());
    }

    public function returnForRevision(Request $request, DelegationRequest $delegationRequest): JsonResponse
    {
        $admin = $this->administrator($request);
        $data = $request->validate(['reason' => 'required|string|max:500']);

        return $this->done('Returned to the requester.', $this->service->returnForRevision($admin, $delegationRequest, $data['reason']));
    }

    public function reject(Request $request, DelegationRequest $delegationRequest): JsonResponse
    {
        $admin = $this->administrator($request);
        $data = $request->validate(['reason' => 'required|string|max:500']);

        return $this->done('Request rejected.', $this->service->reject($admin, $delegationRequest, $data['reason']));
    }

    public function revoke(Request $request, DelegationRequest $delegationRequest): JsonResponse
    {
        $admin = $this->administrator($request);
        $data = $request->validate(['reason' => 'required|string|max:500']);

        return $this->done('Delegation revoked. It stops on the next request.', $this->service->revoke($admin, $delegationRequest, $data['reason']));
    }

    /** GET /delegation/employees?q= — delegate picker: active employees other than the viewer. */
    public function employees(Request $request): JsonResponse
    {
        $user = $this->employee($request);
        $q = trim((string) $request->query('q', ''));

        $rows = User::employees()->where('status', '<>', 'inactive')->where('id', '<>', $user->id)
            ->when($q !== '', fn ($w) => $w->where('name', 'like', "%{$q}%"))
            ->orderBy('name')->limit(15)->get(['id', 'name', 'position']);

        return response()->json(['employees' => $rows->map(fn ($u) => ['id' => $u->id, 'name' => $u->name, 'position' => $u->position])->all()]);
    }

    // ─── helpers ────────────────────────────────────────────────────────────

    private function employee(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->isEmployeeAccount(), 403);

        return $user;
    }

    private function administrator(Request $request): User
    {
        $user = $this->employee($request);
        abort_unless($user->isSuperAdmin(), 403, 'Only an Administrator can do this.');

        return $user;
    }

    private function isParty(User $user, DelegationRequest $r): bool
    {
        return in_array($user->id, [$r->delegator_id, $r->delegate_id, $r->filed_by], true)
            || $user->isSuperAdmin() || $user->hasPermission('roles.assign');
    }

    private function done(string $message, DelegationRequest $r, int $status = 200): JsonResponse
    {
        return response()->json(['message' => $message, 'request' => $this->presenter->request($r->fresh())], $status);
    }
}
