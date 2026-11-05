<?php

namespace App\Http\Controllers\IPCRV2;

use App\Http\Controllers\Controller;
use App\Models\Division;
use App\Models\IPCRRatingPeriod;
use App\Models\IPCRV2\IpcrV2Record;
use App\Services\IPCRV2\IpcrV2EvidenceService;
use App\Services\IPCRV2\IpcrV2MonitoringReportService;
use App\Services\IPCRV2\IpcrV2MonitoringService;
use App\Services\IPCRV2\IpcrV2ProgressReportService;
use App\Services\IPCRV2\IpcrV2TrailService;
use App\Services\IPCRV2\IpcrV2WorkflowService;
use App\Services\PersonNameFormatter;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Inertia\Inertia;

/**
 * Read-only progress monitoring for raters (supervisors, unit heads, Division Chiefs) and, campus-wide, OCD / PMT / HR /
 * Administrator. Visibility is decided by IpcrV2MonitoringService; this controller never changes a record.
 */
class MonitoringController extends Controller
{
    private const PER_PAGE = 20;

    public function __construct(
        private IpcrV2MonitoringService $monitoring,
        private IpcrV2EvidenceService $evidence,
        private PersonNameFormatter $nameFormatter,
        private IpcrV2ProgressReportService $reports,
        private IpcrV2WorkflowService $workflow,
        private IpcrV2TrailService $trail,
    ) {}

    public function index(Request $request)
    {
        $viewer = $request->user();

        $periods = IPCRRatingPeriod::orderByDesc('start_date')->orderByDesc('id')->get(['id', 'label', 'is_current']);
        $filters = $this->filtersFrom($request, $periods);

        // Counts reflect everything the filters allow except the attention filter itself.
        $all     = $this->monitoring->rows($viewer, array_merge($filters, ['attention' => null]));
        $summary = $this->monitoring->summarize($all);
        $rows    = $filters['attention'] ? $all->where('attention', $filters['attention'])->values() : $all;

        $page      = LengthAwarePaginator::resolveCurrentPage();
        $paginator = new LengthAwarePaginator(
            $rows->forPage($page, self::PER_PAGE)->values(),
            $rows->count(),
            self::PER_PAGE,
            $page,
            ['path' => $request->url(), 'query' => $request->query()],
        );

        return Inertia::render('IPCRV2/Monitoring/Index', [
            'rows'        => $paginator,
            'summary'     => $summary,
            'rollup'      => $this->monitoring->rollup($all, $viewer),
            'filters'     => $filters,
            'periods'     => $periods,
            'divisions'   => $this->monitoring->isCampusWide($viewer) ? Division::where('status', '<>', 'inactive')->orderBy('division_name')->get(['id', 'division_name as name']) : [],
            'scopeLabel'  => $this->monitoring->scopeLabel($viewer),
            'campusWide'  => $this->monitoring->isCampusWide($viewer),
        ]);
    }

    /** The printable report for the viewer's scope, honouring the same filters as the page. */
    public function report(Request $request, IpcrV2MonitoringReportService $report)
    {
        $periods = IPCRRatingPeriod::orderByDesc('start_date')->orderByDesc('id')->get(['id', 'label', 'is_current']);
        $filters = $this->filtersFrom($request, $periods);

        abort_if($this->monitoring->scopedUserIds($request->user())?->isEmpty(), 403, 'You have no employees to report on.');

        return $report->stream($request->user(), array_merge($filters, ['attention' => null]));
    }

    private function filtersFrom(Request $request, $periods): array
    {
        $periodId = $request->integer('period_id') ?: ($periods->firstWhere('is_current', true)?->id ?? $periods->first()?->id);

        return [
            'period_id'   => $periodId,
            'stage'       => $request->query('stage') === 'all' ? 'all' : 'active',
            'division_id' => $request->integer('division_id') ?: null,
            'attention'   => in_array($request->query('attention'), ['high', 'watch', 'ok'], true) ? $request->query('attention') : null,
            'search'      => trim((string) $request->query('search', '')) ?: null,
        ];
    }

    public function show(Request $request, int $id)
    {
        $record = IpcrV2Record::with(['user.pds.personalInfo', 'coreItems', 'supportItems', 'period', 'coachingSessions', 'statusLogs.actor:id,name'])->findOrFail($id);

        abort_unless($this->monitoring->canMonitor($request->user(), $record), 403, 'You are not assigned to monitor this employee.');

        $formattedName = $this->nameFormatter->formal($record->user);

        $row = $this->monitoring->rows($request->user(), ['period_id' => $record->rating_period_id, 'stage' => 'all'])->firstWhere('id', $record->id);

        $record->coreItems->load('milestones');
        $record->supportItems->load('milestones');

        $cycles = $this->reports->cycles($record, $record->progressReports()->with('reviews')->get()->keyBy('cycle_key'))
            ->sortByDesc('end')->values()
            ->map(fn ($c) => [
                'key' => $c['key'], 'label' => $c['label'], 'start' => $c['start'], 'end' => $c['end'], 'state' => $c['state'],
                'report' => $c['report'] ? [
                    'id' => $c['report']->id, 'narrative' => $c['report']->narrative, 'snapshot' => $c['report']->snapshot,
                    'submitted_at' => $c['report']->submitted_at?->toDateTimeString(), 'reviewed_at' => $c['report']->reviewed_at?->toDateTimeString(),
                    'reviewer_comment' => $c['report']->reviewer_comment,
                    'reviews' => $c['report']->reviews->map(fn ($v) => [
                        'item_key' => $v->ipcr_v2_core_item_id ? 'core:' . $v->ipcr_v2_core_item_id : 'support:' . $v->ipcr_v2_support_item_id,
                        'flag' => $v->flag, 'comment' => $v->comment,
                    ])->values(),
                ] : null,
            ]);

        return Inertia::render('IPCRV2/Monitoring/Show', [
            // Explicit payload: never the raw model graph (the employee's PDS, signature snapshots, etc. stay server-side).
            'ipcr'      => $this->payload($record, $formattedName),
            'evidence'  => $this->evidence->forRecord($record),
            'progress'  => $row,
            'cycles'    => $cycles,
            'canReview' => $request->user()->isSuperAdmin() || $this->workflow->canManage($request->user(), $record),
            'trail'     => $this->trail->forRecord($record, $request->user()),
        ]);
    }
    /** Only what the trail page renders. */
    private function payload(IpcrV2Record $record, string $formattedName): array
    {
        $item = fn ($i) => [
            'id'                => $i->id,
            'label'             => $i->label,
            'success_indicator' => $i->success_indicator,
            'target'            => $i->target,
            'weight_percent'    => $i->weight_percent,
            'milestones'        => $i->milestones->map(fn ($m) => [
                'id' => $m->id, 'title' => $m->title, 'due_date' => $m->due_date?->toDateString(),
                'quantity' => $m->quantity, 'status' => $m->status, 'is_overdue' => $m->is_overdue,
            ])->values(),
        ];

        return [
            'id'               => $record->id,
            'status'           => $record->status,
            'rating_period_id' => $record->rating_period_id,
            'user'             => ['formatted_name' => $formattedName, 'position' => $record->user?->position],
            'period'           => ['label' => $record->period?->label],
            'core_items'       => $record->coreItems->map($item)->values(),
            'support_items'    => $record->supportItems->map($item)->values(),
            'status_logs'      => $record->statusLogs->map(fn ($l) => [
                'id' => $l->id, 'action_type' => $l->action_type, 'to_status' => $l->to_status, 'remarks' => $l->remarks,
                'signed_via_pin' => (bool) $l->signed_via_pin, 'created_at' => $l->created_at?->toDateTimeString(),
                'actor' => $l->actor ? ['name' => $l->actor->name] : null,
            ])->values(),
        ];
    }
}
