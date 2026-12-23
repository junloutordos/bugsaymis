<?php

namespace App\Http\Controllers\SoftwareRequests;

use App\Http\Controllers\Controller;
use App\Models\Division;
use App\Models\SoftwareRequest;
use App\Services\AuditLogger;
use App\Support\PerPage;
use App\Support\TableExport;
use Carbon\Carbon;
use Illuminate\Pagination\LengthAwarePaginator;
use App\Services\SoftwareRequests\SoftwareRequestService;
use App\Services\SoftwareRequests\SpecExporter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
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

    private const FILTER_KEYS = ['search', 'type', 'urgency', 'status', 'triage_status', 'risk', 'effort', 'division', 'date_from', 'date_to', 'sort', 'dir'];

    /** @return array<string,mixed> */
    private function queueFilters(Request $request): array
    {
        $tab = $request->query('tab') === 'all' || array_key_exists($request->query('tab'), self::TABS) ? $request->query('tab') : 'review';
        $f = array_map(fn ($v) => is_string($v) ? trim($v) : '', $request->only(self::FILTER_KEYS));

        return $f + ['tab' => $tab, 'statuses' => self::TABS[$tab] ?? null];
    }

    public function queue(Request $request): Response
    {
        $this->authorize('software-requests.manage');

        $f = $this->queueFilters($request);
        $counts = collect(self::TABS)->map(fn ($statuses) => SoftwareRequest::whereIn('status', $statuses)->count())
            ->put('all', SoftwareRequest::count());

        $all = $this->service->queueRows($f);
        $perPage = PerPage::resolve(15);
        $page = max(1, (int) $request->query('page', 1));
        $rows = new LengthAwarePaginator($all->forPage($page, $perPage)->values(), $all->count(), $perPage, $page, [
            'path' => $request->url(), 'query' => $request->query(),
        ]);

        return Inertia::render('SoftwareRequests/Manage/Queue', [
            'tab'       => $f['tab'],
            'counts'    => $counts,
            'requests'  => $rows,
            'filters'   => collect($f)->only(self::FILTER_KEYS)->all(),
            'divisions' => Division::where('status', 'active')->orderBy('division_name')->get(['id', 'division_name as name']),
        ]);
    }

    public function export(Request $request)
    {
        $this->authorize('software-requests.manage');

        $format = $request->query('format') === 'xlsx' ? 'xlsx' : 'csv';
        $f = $this->queueFilters($request);
        $rows = $this->service->queueRows($f)->take(TableExport::LIMIT);

        $fmt = fn (?string $iso) => $iso ? Carbon::parse($iso)->timezone('Asia/Manila')->format('Y-m-d H:i') : '';
        $data = $rows->map(fn ($r) => [
            $r['request_no'], $r['type'], $r['title'], $r['module_key'], $r['requester'], $r['division'], $r['urgency'], $r['status'],
            $r['triage_status'], $r['effort'], $r['top_risk'], $fmt($r['created_at']), $fmt($r['decided_at']), $r['decided_by'],
        ])->all();

        AuditLogger::log([
            'action' => 'report.exported',
            'new_values' => ['report' => 'software_requests', 'format' => $format, 'rows' => count($data), 'filters' => array_filter(collect($f)->except('statuses')->all())],
        ]);

        return TableExport::download($format, 'software-requests', 'Software requests',
            ['Request no.', 'Type', 'Title', 'Module', 'Requester', 'Division', 'Urgency', 'Status', 'Analysis', 'Effort', 'Top risk', 'Filed', 'Decided', 'Decided by'],
            $data);
    }

    public function print(Request $request): Response
    {
        $this->authorize('software-requests.manage');

        $f = $this->queueFilters($request);

        return Inertia::render('SoftwareRequests/Manage/PrintLog', [
            'requests'   => $this->service->queueRows($f)->take(TableExport::LIMIT)->values(),
            'filters'    => collect($f)->only(self::FILTER_KEYS)->all() + ['tab' => $f['tab']],
            'divisions'  => Division::pluck('division_name', 'id'),
            'printed_by' => Auth::user()?->name,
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

    public function destroy(SoftwareRequest $softwareRequest): JsonResponse
    {
        $this->authorize('software-requests.manage');

        try {
            $this->service->delete($softwareRequest, Auth::user());
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        // The sidebar counts are cached for a minute.
        Cache::forget('badge.swr_queue.u'.Auth::id());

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
