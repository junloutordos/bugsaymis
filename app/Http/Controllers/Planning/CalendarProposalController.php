<?php

namespace App\Http\Controllers\Planning;

use App\Http\Controllers\Controller;
use App\Models\Planning\CalendarActivity;
use App\Models\Planning\CalendarProposal;
use App\Models\User;
use App\Services\Planning\CalendarProposalService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/** JSON endpoints behind the proposal wizard (flowchart steps 1–5). */
class CalendarProposalController extends Controller
{
    public function __construct(private CalendarProposalService $service) {}

    /** Step 1 data: the entries I may propose against, plus the entries I could cancel to fund it. */
    public function options(Request $request): JsonResponse
    {
        $user = Auth::user();
        $open = ['programmed', 'rescheduled'];

        $activities = CalendarActivity::with(['dates', 'coProponents:id'])->whereIn('status', $open)
            ->when(! $user->hasPermission('planning.calendar.manage'), fn ($q) => $q->where('proponent_id', $user->id))
            ->orderBy('title')->get()
            ->map(fn ($a) => $a->forUser($user));

        $reserved = DB::table('calendar_proposal_cancellations as c')
            ->join('calendar_proposals as p', 'p.id', '=', 'c.proposal_id')
            ->whereIn('p.status', ['draft', 'awaiting_confirmation', 'settled'])
            ->where('p.updated_at', '>=', now()->subDays(CalendarProposalService::STALE_AFTER_DAYS))
            ->when($request->integer('proposal'), fn ($q, $id) => $q->where('p.id', '<>', $id))
            ->pluck('c.cancelled_activity_id');

        $cancellable = CalendarActivity::with(['dates', 'coProponents:id'])->whereIn('status', $open)
            ->whereNotIn('id', $reserved)
            ->when($request->integer('exclude'), fn ($q, $id) => $q->where('id', '<>', $id))
            ->orderBy('title')->get()
            ->map(fn ($a) => $a->forUser($user));

        return response()->json(['activities' => $activities->values(), 'cancellable' => $cancellable->values()]);
    }

    public function start(Request $request): JsonResponse
    {
        $user = Auth::user();
        $data = $request->validate([
            'activity_id' => ['nullable', 'exists:calendar_activities,id'],
            'title'       => ['required', 'string', 'max:255'],
            'budget'      => ['required', 'numeric', 'min:0', 'max:999999999'],
            'kind'        => ['nullable', 'in:activity,competition'],
        ]);

        if (! empty($data['activity_id'])) {
            $a = CalendarActivity::findOrFail($data['activity_id']);
            abort_unless($a->proponent_id === $user->id || $user->hasPermission('planning.calendar.manage'), 403);
        }

        return response()->json($this->present($this->service->start($user, $data), $user), 201);
    }

    public function show(CalendarProposal $proposal): JsonResponse
    {
        $this->authorizeOwner($proposal);

        return response()->json($this->present($proposal, Auth::user()));
    }

    public function cancellations(Request $request, CalendarProposal $proposal): JsonResponse
    {
        $this->authorizeOwner($proposal);
        $data = $request->validate(['cancelled_ids' => ['present', 'array'], 'cancelled_ids.*' => ['integer']]);
        $this->service->setCancellations($proposal, $data['cancelled_ids']);

        return response()->json($this->present($proposal->fresh(), Auth::user()));
    }

    public function dates(Request $request, CalendarProposal $proposal): JsonResponse
    {
        $this->authorizeOwner($proposal);
        $data = $request->validate(['dates' => ['required', 'array', 'min:1', 'max:120'], 'dates.*' => ['date']]);
        $result = $this->service->selectDates($proposal, $data['dates']);

        return response()->json($this->present($proposal->fresh(), Auth::user()) + [
            'message'  => $result['status'] === 'awaiting_confirmation' ? CalendarProposalService::MSG_WAITING : null,
            'warnings' => $result['warnings'],
        ]);
    }

    public function discard(CalendarProposal $proposal): JsonResponse
    {
        $this->authorizeOwner($proposal);
        $this->service->discard($proposal);

        return response()->json(['ok' => true]);
    }

    private function authorizeOwner(CalendarProposal $p): void
    {
        abort_unless($p->proponent_id === Auth::id(), 403);
    }

    /** Wizard state. Amounts only go to budget holders; everyone else gets the verdict and message. */
    private function present(CalendarProposal $p, User $viewer): array
    {
        $req = $this->service->requirements($p);
        $suff = $this->service->sufficiency($p);
        $budgetHolder = $viewer->hasPermission('planning.calendar.budget');

        return [
            'id'                   => $p->id,
            'status'               => $p->status,
            'title'                => $p->title,
            'kind'                 => $p->kind,
            'calendar_activity_id' => $p->calendar_activity_id,
            'proposed_budget'      => (float) $p->proposed_budget,
            'proposed_dates'       => $p->proposed_dates ?? [],
            'requirements'         => ['needs_cancellation' => $req['needs_cancellation']],
            'sufficiency'          => ['ok' => $suff['ok'], 'message' => $suff['message']]
                + ($budgetHolder ? ['need' => $suff['need'], 'covered' => $suff['covered'], 'shortfall' => $suff['shortfall']] : []),
            'cancellations'        => $p->cancellations()->with('cancelledActivity.dates')->get()->map(fn ($c) => [
                'activity_id' => $c->cancelled_activity_id,
                'title'       => $c->cancelledActivity?->title,
                'dates'       => $c->cancelledActivity?->dates->pluck('date')->map->format('Y-m-d')->all() ?? [],
            ])->values(),
            'requests'             => $p->changeRequests()->with(['affectedActivity', 'holder:id,name'])->where('status', '<>', 'expired')->orderBy('id')->get()->map(fn ($r) => [
                'id'             => $r->id,
                'status'         => $r->status,
                'depth'          => $r->depth,
                'holder_name'    => $r->holder?->name,
                'activity_title' => $r->affectedActivity?->title,
                'requested_dates' => $r->requested_dates,
                'new_dates'      => $r->new_dates,
                'due_at'         => $r->due_at?->toIso8601String(),
            ])->values(),
        ];
    }
}
