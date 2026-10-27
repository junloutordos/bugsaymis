<?php

namespace App\Http\Controllers\Planning;

use App\Http\Controllers\Controller;
use App\Models\Planning\CalendarDateChangeRequest;
use App\Services\Planning\CalendarProposalService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/** The date holder's side of flowchart step 5: accept (and move) or reject a proposed date change. */
class CalendarChangeRequestController extends Controller
{
    public function __construct(private CalendarProposalService $service) {}

    public function index(): JsonResponse
    {
        $user = Auth::user();
        $override = $user->hasPermission('planning.calendar.override');

        $rows = CalendarDateChangeRequest::with(['affectedActivity.dates', 'proposal.proponent:id,name'])
            ->whereIn('status', CalendarDateChangeRequest::OPEN)
            ->where(fn ($q) => $q->where('holder_id', $user->id)
                ->when($override, fn ($q2) => $q2->orWhere('status', 'escalated')))
            ->orderBy('due_at')->get()
            ->map(fn ($r) => [
                'id'              => $r->id,
                'status'          => $r->status,
                'due_at'          => $r->due_at?->toIso8601String(),
                'depth'           => $r->depth,
                'requested_dates' => $r->requested_dates,
                'activity'        => [
                    'id'    => $r->affectedActivity->id,
                    'title' => $r->affectedActivity->title,
                    'dates' => $r->affectedActivity->dates->pluck('date')->map->format('Y-m-d')->all(),
                ],
                'proponent_name'  => $r->proposal->proponent?->name,
                'proposal_title'  => $r->proposal->title,
                'as_override'     => $r->holder_id !== $user->id,
            ])->values();

        return response()->json(['requests' => $rows]);
    }

    public function respond(Request $request, CalendarDateChangeRequest $changeRequest): JsonResponse
    {
        $user = Auth::user();
        abort_unless(
            $changeRequest->holder_id === $user->id
                || ($changeRequest->status === 'escalated' && $user->hasPermission('planning.calendar.override')),
            403
        );

        $data = $request->validate([
            'accept'    => ['required', 'boolean'],
            'new_dates' => ['nullable', 'array', 'max:120'],
            'new_dates.*' => ['date'],
        ]);

        $proposal = $this->service->respond($changeRequest, (bool) $data['accept'], $data['new_dates'] ?? null);

        return response()->json(['ok' => true, 'proposal_status' => $proposal->status]);
    }
}
