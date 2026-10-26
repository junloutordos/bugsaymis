<?php

namespace App\Http\Controllers\SoftwareRequests;

use App\Http\Controllers\Controller;
use App\Models\SoftwareRequest;
use App\Services\SoftwareRequests\SoftwareRequestService;
use App\Services\SoftwareRequests\SpecExporter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;

class SoftwareRequestReviewController extends Controller
{
    private const TABS = [
        'review'         => ['submitted', 'triaged', 'deferred'],
        'needs_info'     => ['needs_info'],
        'approved'       => ['approved'],
        'in_development' => ['in_development'],
        'closed'         => ['released', 'declined'],
    ];

    public function __construct(private SoftwareRequestService $service, private SpecExporter $spec) {}

    public function queue(Request $request): Response
    {
        $this->authorize('software-requests.manage');

        $tab = array_key_exists($request->query('tab'), self::TABS) ? $request->query('tab') : 'review';

        $counts = collect(self::TABS)->map(fn ($statuses) => SoftwareRequest::whereIn('status', $statuses)->count());

        $rows = SoftwareRequest::with('reporter.division')
            ->whereIn('status', self::TABS[$tab])
            ->orderByRaw("FIELD(urgency, 'high', 'normal', 'low')")
            ->orderBy('created_at')
            ->get()
            ->map(function ($r) {
                $levels = collect($r->triage['risks'] ?? [])->pluck('level');

                return [
                    'id'            => $r->id,
                    'request_no'    => $r->request_no,
                    'title'         => $r->title,
                    'type'          => $r->type,
                    'urgency'       => $r->urgency,
                    'status'        => $r->status,
                    'triage_status' => $r->triage_status,
                    'effort'        => $r->triage['effort'] ?? null,
                    'top_risk'      => $levels->contains('high') ? 'high' : ($levels->contains('medium') ? 'medium' : ($levels->isNotEmpty() ? 'low' : null)),
                    'requester'     => $r->reporter?->name,
                    'division'      => $r->reporter?->division?->name,
                    'created_at'    => $r->created_at?->toIso8601String(),
                ];
            });

        return Inertia::render('SoftwareRequests/Manage/Queue', [
            'tab'      => $tab,
            'counts'   => $counts,
            'requests' => $rows,
        ]);
    }

    public function review(SoftwareRequest $softwareRequest): Response
    {
        $this->authorize('software-requests.manage');

        return Inertia::render('SoftwareRequests/Manage/Review', [
            'request'    => $this->service->mapRequest($softwareRequest, true),
            'decidable'  => in_array($softwareRequest->status, SoftwareRequest::DECIDABLE, true),
            'transitions' => $this->service->allowedTransitions($softwareRequest->status),
            'moduleName' => config('software_requests.modules.' . $softwareRequest->module_key),
        ]);
    }

    public function updatePlan(Request $request, SoftwareRequest $softwareRequest): JsonResponse
    {
        $this->authorize('software-requests.manage');

        $data = $request->validate(['plan_md' => 'nullable|string|max:20000']);
        $softwareRequest->update(['plan_md' => $data['plan_md'] ?? null]);

        return response()->json(['ok' => true]);
    }

    public function decide(Request $request, SoftwareRequest $softwareRequest): JsonResponse
    {
        $this->authorize('software-requests.manage');

        $data = $request->validate([
            'action'  => 'required|in:approve,decline,defer,needs_info',
            'note'    => 'nullable|string|max:4000',
            'plan_md' => 'nullable|string|max:20000',
        ]);

        try {
            $updated = $this->service->decide($softwareRequest, Auth::user(), $data['action'], $data['note'] ?? null, $data['plan_md'] ?? null);
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        return response()->json(['status' => $updated->status]);
    }

    public function updateStatus(Request $request, SoftwareRequest $softwareRequest): JsonResponse
    {
        $this->authorize('software-requests.manage');

        $data = $request->validate([
            'status' => 'required|in:' . implode(',', SoftwareRequest::STATUSES),
            'note'   => 'nullable|string|max:4000',
        ]);

        try {
            $updated = $this->service->updateStatus($softwareRequest, Auth::user(), $data['status'], $data['note'] ?? null);
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        return response()->json(['status' => $updated->status]);
    }

    public function retriage(SoftwareRequest $softwareRequest): JsonResponse
    {
        $this->authorize('software-requests.manage');

        if (! in_array($softwareRequest->status, SoftwareRequest::DECIDABLE, true)) {
            return response()->json(['message' => 'This request has already been decided; its analysis is locked.'], 409);
        }

        $this->service->requestTriage($softwareRequest);

        return response()->json(['ok' => true]);
    }

    public function spec(SoftwareRequest $softwareRequest): HttpResponse
    {
        $this->authorize('software-requests.manage');

        return response($this->spec->markdown($softwareRequest), 200, [
            'Content-Type'        => 'text/markdown; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="' . $softwareRequest->request_no . '.md"',
        ]);
    }
}
