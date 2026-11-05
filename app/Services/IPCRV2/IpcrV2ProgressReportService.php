<?php

namespace App\Services\IPCRV2;

use App\Models\Accomplishment;
use App\Models\IPCRV2\IpcrV2ProgressReport;
use App\Models\IPCRV2\IpcrV2ProgressReview;
use App\Models\IPCRV2\IpcrV2Record;
use App\Models\User;
use App\Services\NotificationService;
use App\Services\PerformanceManagement\IPCRWorkflowService;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Periodic progress reports for IPCR V2. The rating period's cadence (monthly | quarterly | off) defines the cycles;
 * the ratee submits a narrative plus an automatic snapshot of what was logged, and the immediate supervisor responds
 * with a per-item flag (On track / At risk / Behind). Flags are signals, never scores: the Q/E/T rating stays the
 * only official rating.
 */
class IpcrV2ProgressReportService
{
    public const CADENCES = ['monthly', 'quarterly', 'off'];

    /** Days after a cycle ends before a missing report counts as overdue. */
    public const GRACE_DAYS = 7;

    public const STATE_OPEN         = 'open';
    public const STATE_DUE          = 'due';
    public const STATE_OVERDUE      = 'overdue';
    public const STATE_SUBMITTED    = 'submitted';
    public const STATE_REVIEWED     = 'reviewed';
    public const STATE_NEEDS_ACTION = 'needs_action';

    public function __construct(
        private IpcrV2WorkflowService $workflow,
        private IPCRWorkflowService $chain,
    ) {}

    /**
     * The cycles of a record from the month its targets were approved until today (or the period end), each tagged
     * with its state. Pass $reports (keyed by cycle_key) to avoid a query per record.
     *
     * @param  Collection<string, IpcrV2ProgressReport>|null  $reports
     * @return Collection<int, array>
     */
    public function cycles(IpcrV2Record $record, ?Collection $reports = null, ?Carbon $today = null): Collection
    {
        $record->loadMissing('period');
        $period  = $record->period;
        $cadence = $period?->progress_cadence ?? 'monthly';
        $today   = ($today ?? Carbon::today())->copy()->startOfDay();

        if ($cadence === 'off' || ! $period?->start_date || ! $period?->end_date || ! $record->target_approved_at) {
            return collect();
        }

        $reports ??= $record->progressReports()->get()->keyBy('cycle_key');
        $approved = $record->target_approved_at->copy()->startOfDay();
        $liveFrom = $period->progress_reports_start?->copy()->startOfDay();
        $periodStart = $period->start_date->copy()->startOfDay();
        $periodEnd   = $period->end_date->copy()->endOfDay();

        $out    = collect();
        $cursor = $periodStart->copy();
        $step   = $cadence === 'quarterly' ? 3 : 1;

        // Walk calendar months/quarters across the period.
        $cursor = $cadence === 'quarterly'
            ? $cursor->copy()->firstOfQuarter()
            : $cursor->copy()->startOfMonth();

        while ($cursor->lte($periodEnd) && $cursor->lte($today)) {
            $natEnd = $cursor->copy()->addMonthsNoOverflow($step)->subDay()->endOfDay();
            $start  = $cursor->lt($periodStart) ? $periodStart->copy() : $cursor->copy();
            $end    = $natEnd->gt($periodEnd) ? $periodEnd->copy()->startOfDay() : $natEnd->copy()->startOfDay();

            // Cycles that closed before targets were approved, or before reporting went live for the period, are not owed.
            if ($end->gte($approved) && (! $liveFrom || $end->gte($liveFrom))) {
                $key    = $cadence === 'quarterly' ? $cursor->format('Y') . '-Q' . $cursor->quarter : $cursor->format('Y-m');
                $label  = $cadence === 'quarterly' ? 'Q' . $cursor->quarter . ' ' . $cursor->format('Y') : $cursor->format('F Y');
                $report = $reports[$key] ?? null;

                $out->push([
                    'key'    => $key,
                    'label'  => $label,
                    'start'  => $start->toDateString(),
                    'end'    => $end->toDateString(),
                    'state'  => $report ? $this->stateOfReport($report) : $this->stateOfMissing($end, $today),
                    'report' => $report,
                ]);
            }

            $cursor->addMonthsNoOverflow($step);
        }

        return $out->values();
    }

    private function stateOfReport(IpcrV2ProgressReport $r): string
    {
        return match ($r->status) {
            IpcrV2ProgressReport::STATUS_REVIEWED     => self::STATE_REVIEWED,
            IpcrV2ProgressReport::STATUS_NEEDS_ACTION => self::STATE_NEEDS_ACTION,
            default                                   => self::STATE_SUBMITTED,
        };
    }

    private function stateOfMissing(Carbon $end, Carbon $today): string
    {
        if ($today->lte($end)) {
            return self::STATE_OPEN;
        }

        return $today->lte($end->copy()->addDays(self::GRACE_DAYS)) ? self::STATE_DUE : self::STATE_OVERDUE;
    }

    /**
     * What the employee did inside one cycle, per item, from the diary and the milestones. Stored with the report so a
     * later edit of the diary does not rewrite history.
     *
     * @return array{items: array<int, array>, totals: array}
     */
    public function snapshot(IpcrV2Record $record, string $start, string $end): array
    {
        $record->loadMissing(['coreItems.milestones', 'supportItems.milestones']);

        $entries = Accomplishment::where('user_id', $record->user_id)
            ->whereBetween('accomplishment_date', [$start, $end])
            ->where(fn ($q) => $q->whereIn('ipcr_v2_core_item_id', $record->coreItems->pluck('id'))
                ->orWhereIn('ipcr_v2_support_item_id', $record->supportItems->pluck('id')))
            ->get(['id', 'ipcr_v2_core_item_id', 'ipcr_v2_support_item_id', 'quantity']);

        $today = Carbon::today();
        $make  = function (string $kind, $items) use ($entries, $start, $end, $today) {
            $col = $kind === 'core' ? 'ipcr_v2_core_item_id' : 'ipcr_v2_support_item_id';

            return $items->map(function ($i) use ($kind, $col, $entries, $start, $end, $today) {
                $mine = $entries->where($col, $i->id);

                return [
                    'kind'                => $kind,
                    'id'                  => $i->id,
                    'label'               => $i->label,
                    'entries'             => $mine->count(),
                    'quantity'            => (float) $mine->sum('quantity'),
                    'milestones_total'    => $i->milestones->count(),
                    'milestones_done'     => $i->milestones->where('status', 'done')->count(),
                    'milestones_done_in_cycle' => $i->milestones->filter(fn ($m) => $m->completed_at && $m->completed_at->between(Carbon::parse($start)->startOfDay(), Carbon::parse($end)->endOfDay()))->count(),
                    'milestones_overdue'  => $i->milestones->filter(fn ($m) => $m->status !== 'done' && $m->due_date && $m->due_date->lt($today))->count(),
                ];
            });
        };

        $items = $make('core', $record->coreItems)->concat($make('support', $record->supportItems))->values();

        return [
            'items'  => $items->all(),
            'totals' => [
                'entries'            => $items->sum('entries'),
                'quantity'           => $items->sum('quantity'),
                'milestones_done_in_cycle' => $items->sum('milestones_done_in_cycle'),
                'milestones_overdue' => $items->sum('milestones_overdue'),
            ],
        ];
    }

    /**
     * Everything the ratee's "Reports" tab needs: per open record, its cycles (newest first) with state, a live
     * preview of what would be reported, and — once submitted — the report and the supervisor's flags.
     *
     * @return array<int, array>
     */
    public function overviewFor(User $user): array
    {
        return IpcrV2Record::with(['period', 'progressReports.reviews', 'coreItems.milestones', 'supportItems.milestones'])
            ->where('user_id', $user->id)->get()
            ->filter(fn (IpcrV2Record $r) => $r->isMutable())
            ->map(function (IpcrV2Record $r) {
                $cycles = $this->cycles($r, $r->progressReports->keyBy('cycle_key'))
                    ->sortByDesc('end')->values()
                    ->map(function (array $c) {
                        /** @var IpcrV2ProgressReport|null $rep */
                        $rep = $c['report'];

                        return [
                            'key'      => $c['key'],
                            'label'    => $c['label'],
                            'start'    => $c['start'],
                            'end'      => $c['end'],
                            'state'    => $c['state'],
                            'report'   => $rep ? [
                                'id'               => $rep->id,
                                'narrative'        => $rep->narrative,
                                'submitted_at'     => $rep->submitted_at?->toDateTimeString(),
                                'reviewed_at'      => $rep->reviewed_at?->toDateTimeString(),
                                'reviewer_comment' => $rep->reviewer_comment,
                                'snapshot'         => $rep->snapshot,
                                'reviews'          => $rep->reviews->map(fn ($v) => [
                                    'item_key' => $v->ipcr_v2_core_item_id ? 'core:' . $v->ipcr_v2_core_item_id : 'support:' . $v->ipcr_v2_support_item_id,
                                    'flag'     => $v->flag,
                                    'comment'  => $v->comment,
                                ])->values(),
                            ] : null,
                        ];
                    });

                // Live preview only for cycles that can still be (re)submitted.
                $cycles = $cycles->map(function (array $c) use ($r) {
                    $c['preview'] = $c['state'] === self::STATE_REVIEWED ? null : $this->snapshot($r, $c['start'], $c['end']);

                    return $c;
                });

                return [
                    'record_id' => $r->id,
                    'period'    => $r->period?->label,
                    'cadence'   => $r->period?->progress_cadence ?? 'monthly',
                    'status'    => $r->status,
                    'cycles'    => $cycles->values()->all(),
                ];
            })->values()->all();
    }

    /** The ratee submits (or, until reviewed, edits; after "needs action", resubmits) the report for one cycle. */
    public function submit(IpcrV2Record $record, User $user, string $cycleKey, string $narrative): IpcrV2ProgressReport
    {
        $this->workflow->assertOwner($user, $record);
        $this->workflow->assertMutable($record);

        $cycle = $this->cycles($record)->firstWhere('key', $cycleKey);
        if (! $cycle) {
            throw ValidationException::withMessages(['cycle_key' => 'That reporting cycle is not available for this IPCR.']);
        }

        $existing = $cycle['report'];
        if ($existing && $existing->status === IpcrV2ProgressReport::STATUS_REVIEWED) {
            throw ValidationException::withMessages(['cycle_key' => 'This report has already been reviewed by your supervisor.']);
        }

        $report = DB::transaction(fn () => IpcrV2ProgressReport::updateOrCreate(
            ['ipcr_v2_id' => $record->id, 'cycle_key' => $cycleKey],
            [
                'cycle_start'  => $cycle['start'],
                'cycle_end'    => $cycle['end'],
                'narrative'    => trim($narrative),
                'snapshot'     => $this->snapshot($record, $cycle['start'], $cycle['end']),
                'status'       => IpcrV2ProgressReport::STATUS_SUBMITTED,
                'submitted_at' => now(),
                'submitted_by' => $user->id,
            ],
        ));

        $record->loadMissing('user', 'period');
        $supervisor = $this->chain->immediateSupervisorFor($record->user);
        if ($supervisor) {
            NotificationService::notifyUser(
                $supervisor,
                'IPCR Progress',
                $record->user->name . ' — ' . $cycle['label'],
                'Progress report submitted',
                route('ipcr-v2-monitoring.show', $record->id),
                null,
            );
        }

        return $report;
    }

    /**
     * The supervisor's response. $flags: [['item_type' => core|support, 'item_id' => int, 'flag' => ..., 'comment' => ?], ...].
     * "request_action" needs an overall comment and sends the report back to the ratee.
     */
    public function review(IpcrV2ProgressReport $report, User $reviewer, array $flags, ?string $comment, string $action): IpcrV2ProgressReport
    {
        $record = $report->record()->with('user', 'coreItems:id,ipcr_v2_id', 'supportItems:id,ipcr_v2_id')->firstOrFail();
        $this->workflow->assertMutable($record);

        if ($action === 'request_action' && blank($comment)) {
            throw ValidationException::withMessages(['comment' => 'Say what you need from the employee.']);
        }

        DB::transaction(function () use ($report, $reviewer, $flags, $comment, $action, $record) {
            foreach ($flags as $f) {
                $col   = $f['item_type'] === 'core' ? 'ipcr_v2_core_item_id' : 'ipcr_v2_support_item_id';
                $owned = ($f['item_type'] === 'core' ? $record->coreItems : $record->supportItems)->contains('id', $f['item_id']);
                if (! $owned) {
                    throw ValidationException::withMessages(['flags' => 'One of the flagged items does not belong to this IPCR.']);
                }

                IpcrV2ProgressReview::updateOrCreate(
                    ['progress_report_id' => $report->id, $col => $f['item_id']],
                    ['flag' => $f['flag'], 'comment' => filled($f['comment'] ?? null) ? trim($f['comment']) : null, 'reviewed_by_id' => $reviewer->id],
                );
            }

            $report->update([
                'status'           => $action === 'request_action' ? IpcrV2ProgressReport::STATUS_NEEDS_ACTION : IpcrV2ProgressReport::STATUS_REVIEWED,
                'reviewed_at'      => now(),
                'reviewed_by_id'   => $reviewer->id,
                'reviewer_comment' => filled($comment) ? trim($comment) : null,
            ]);
        });

        if ($record->user) {
            NotificationService::notifyUser(
                $record->user,
                'IPCR Progress',
                $report->cycle_key,
                $action === 'request_action' ? 'Supervisor requested action on your progress report' : 'Progress report reviewed',
                route('my-accomplishments.index'),
                $comment,
            );
        }

        return $report->fresh();
    }
}
