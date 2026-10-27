<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AccessDelegation;
use App\Models\User;
use App\Services\Rbac\DelegationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Access Control → Delegations. "Delegate D covers Delegator T's work in these
 * modules" — see App\Services\Rbac\DelegationService. Routes sit behind
 * `permission:roles.assign`; creating or ending a delegation additionally
 * requires the Administrator role.
 */
class DelegationController extends Controller
{
    public function __construct(private DelegationService $delegations) {}

    /**
     * GET /admin/rbac/delegations?status=current|history|all&q=
     */
    public function index(Request $request): JsonResponse
    {
        $status = in_array($request->query('status'), ['current', 'history', 'all'], true) ? $request->query('status') : 'current';

        $query = AccessDelegation::with(['delegator:id,name,position', 'delegate:id,name,position', 'creator:id,name', 'endedBy:id,name'])
            ->latest('id');

        if ($status === 'current') {
            $query->where('status', AccessDelegation::STATUS_ACTIVE)
                ->where(fn ($q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', now()->toDateString()));
        } elseif ($status === 'history') {
            $query->where(fn ($q) => $q->where('status', AccessDelegation::STATUS_ENDED)
                ->orWhere('ends_on', '<', now()->toDateString()));
        }

        if ($search = trim((string) $request->query('q', ''))) {
            $query->where(fn ($q) => $q
                ->whereHas('delegator', fn ($u) => $u->where('name', 'like', "%{$search}%"))
                ->orWhereHas('delegate', fn ($u) => $u->where('name', 'like', "%{$search}%")));
        }

        $page = $query->paginate(min((int) $request->query('per_page', 20), 100));
        $page->getCollection()->transform(fn (AccessDelegation $d) => $this->present($d));

        return response()->json($page);
    }

    /**
     * POST /admin/rbac/delegations
     * Body: { delegator_id, delegate_id, modules: [..], starts_on?, ends_on?, reason? }
     */
    public function store(Request $request): JsonResponse
    {
        abort_unless($request->user()->isSuperAdmin(), 403, 'Only an Administrator can create a delegation.');

        $data = $request->validate([
            'delegator_id' => 'required|integer|exists:users,id',
            'delegate_id'  => 'required|integer|exists:users,id',
            'modules'      => 'required|array|min:1',
            'modules.*'    => 'string|in:'.implode(',', array_keys(AccessDelegation::MODULES)),
            'starts_on'    => 'nullable|date',
            'ends_on'      => 'nullable|date|after_or_equal:starts_on',
            'reason'       => 'nullable|string|max:500',
        ]);

        $delegation = $this->delegations->create(
            $request->user(),
            User::findOrFail($data['delegator_id']),
            User::findOrFail($data['delegate_id']),
            $data['modules'],
            $data['starts_on'] ?? null,
            $data['ends_on'] ?? null,
            $data['reason'] ?? null,
        );

        return response()->json(['message' => 'Delegation started.', 'delegation' => $this->present($delegation->load(['creator:id,name', 'endedBy:id,name']))], 201);
    }

    /**
     * POST /admin/rbac/delegations/{delegation}/end
     * Body: { reason? }
     */
    public function end(Request $request, AccessDelegation $delegation): JsonResponse
    {
        abort_unless($request->user()->isSuperAdmin(), 403, 'Only an Administrator can end a delegation.');

        $data = $request->validate(['reason' => 'nullable|string|max:500']);

        $ended = $this->delegations->end($request->user(), $delegation, $data['reason'] ?? null);

        return response()->json(['message' => 'Delegation ended.', 'delegation' => $this->present($ended->load(['creator:id,name', 'endedBy:id,name']))]);
    }

    private function present(AccessDelegation $d): array
    {
        return [
            'id'         => $d->id,
            'delegator'  => $d->delegator ? ['id' => $d->delegator->id, 'name' => $d->delegator->name, 'position' => $d->delegator->position] : null,
            'delegate'   => $d->delegate ? ['id' => $d->delegate->id, 'name' => $d->delegate->name, 'position' => $d->delegate->position] : null,
            'modules'    => collect((array) $d->modules)->map(fn ($m) => ['key' => $m, 'label' => AccessDelegation::MODULES[$m] ?? $m])->values()->all(),
            'starts_on'  => $d->starts_on?->toDateString(),
            'ends_on'    => $d->ends_on?->toDateString(),
            'status'     => $d->status,
            'phase'      => $d->phase(),
            'reason'     => $d->reason,
            'created_by' => $d->creator?->name,
            'created_at' => $d->created_at?->toIso8601String(),
            'ended_by'   => $d->endedBy?->name,
            'ended_at'   => $d->ended_at?->toIso8601String(),
            'end_reason' => $d->end_reason,
        ];
    }
}
