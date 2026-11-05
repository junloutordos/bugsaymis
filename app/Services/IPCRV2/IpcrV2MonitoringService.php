<?php

namespace App\Services\IPCRV2;

use App\Models\Division;
use App\Models\FacultyLoading\AcademicUnit;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\IPCRV2\IpcrV2ProgressReport;
use App\Models\IPCRV2\IpcrV2Record;
use App\Models\Office;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Progress monitoring for IPCR V2: who a viewer may monitor, and how each ratee is progressing between "Targets
 * Approved" and the rating. Read-only and derived from existing data (records, items, the My Accomplishments diary,
 * coaching sessions) — it stores nothing and never grants rating or edit rights.
 */
class IpcrV2MonitoringService
{
    public const ATTENTION_OK    = 'ok';
    public const ATTENTION_WATCH = 'watch';
    public const ATTENTION_HIGH  = 'high';

    /** Roles that monitor the whole campus, read-only (Administrator is covered by isSuperAdmin). */
    private const CAMPUS_ROLES = ['OCD', 'PMT', 'HR'];

    /** Statuses that are still "in progress" — before the rater has rated. */
    public const ACTIVE_STATUSES = [
        IpcrV2WorkflowService::STATUS_NEW_TARGET,
        IpcrV2WorkflowService::STATUS_FOR_REVIEW,
        IpcrV2WorkflowService::STATUS_RETURNED,
        IpcrV2WorkflowService::STATUS_TARGETS_APPROVED,
        IpcrV2WorkflowService::STATUS_FOR_RATING,
    ];

    private const PRE_APPROVAL_STATUSES = [
        IpcrV2WorkflowService::STATUS_NEW_TARGET,
        IpcrV2WorkflowService::STATUS_FOR_REVIEW,
        IpcrV2WorkflowService::STATUS_RETURNED,
    ];

    public function __construct(private IpcrV2ProgressReportService $reports, private IpcrV2ExternalActivityService $external) {}

    public function isCampusWide(User $viewer): bool
    {
        return $viewer->isSuperAdmin() || $viewer->hasAnyRole(self::CAMPUS_ROLES);
    }

    /**
     * Employees this viewer monitors, or null for "everyone" (campus-wide viewers). A Division Chief gets their
     * division; a unit head gets the offices they head and the current-year academic units they head. Never the
     * viewer themselves.
     */
    public function scopedUserIds(User $viewer): ?Collection
    {
        if ($this->isCampusWide($viewer)) {
            return null;
        }

        $divisionIds = Division::where('division_chief_id', $viewer->id)->pluck('id');
        $officeIds   = Office::where('unit_head', $viewer->id)->pluck('id');
        $syId        = SchoolYear::where('is_current', true)->value('id');
        $unitIds     = $syId
            ? AcademicUnit::active()->where('school_year_id', $syId)->where('head_user_id', $viewer->id)->pluck('id')
            : collect();

        if ($divisionIds->isEmpty() && $officeIds->isEmpty() && $unitIds->isEmpty()) {
            return collect();
        }

        return User::query()
            ->where('id', '<>', $viewer->id)
            ->where(function ($q) use ($divisionIds, $officeIds, $unitIds) {
                $q->when($divisionIds->isNotEmpty(), fn ($q) => $q->orWhereIn('division_id', $divisionIds))
                  ->when($officeIds->isNotEmpty(), fn ($q) => $q->orWhereIn('office_id', $officeIds))
                  ->when($unitIds->isNotEmpty(), fn ($q) => $q->orWhereIn('academic_unit_id', $unitIds));
            })
            ->pluck('id');
    }

    public function scopeLabel(User $viewer): string
    {
        if ($this->isCampusWide($viewer)) {
            return 'All employees';
        }

        $parts = [];
        $divisions = Division::where('division_chief_id', $viewer->id)->pluck('division_name');
        if ($divisions->isNotEmpty()) {
            $parts[] = $divisions->implode(', ');
        }
        $offices = Office::where('unit_head', $viewer->id)->pluck('name');
        if ($offices->isNotEmpty()) {
            $parts[] = $offices->implode(', ');
        }

        return $parts ? implode(' · ', $parts) : 'Your unit';
    }

    public function canMonitor(User $viewer, IpcrV2Record $record): bool
    {
        $ids = $this->scopedUserIds($viewer);

        return $ids === null || $ids->contains($record->user_id);
    }

    /**
     * One row of progress metrics per record in scope.
     *
     * @param  array{period_id?: int|null, stage?: string|null, status?: string|null, division_id?: int|null, search?: string|null, attention?: string|null}  $filters
     * @return Collection<int, array>
     */
    public function rows(User $viewer, array $filters = []): Collection
    {
        $userIds = $this->scopedUserIds($viewer);
        if ($userIds !== null && $userIds->isEmpty()) {
            return collect();
        }

        $records = IpcrV2Record::query()
            ->with(['period:id,label,start_date,end_date,status,progress_cadence,progress_reports_start', 'user:id,name,position,division_id,office_id'])
            ->when($userIds !== null, fn ($q) => $q->whereIn('user_id', $userIds))
            ->when($filters['period_id'] ?? null, fn ($q, $id) => $q->where('rating_period_id', $id))
            ->when($filters['status'] ?? null, fn ($q, $s) => $q->where('status', $s),
                fn ($q) => ($filters['stage'] ?? 'active') === 'all' ? $q : $q->whereIn('status', self::ACTIVE_STATUSES))
            ->when($filters['division_id'] ?? null, fn ($q, $d) => $q->whereHas('user', fn ($u) => $u->where('division_id', $d)))
            ->when($filters['search'] ?? null, fn ($q, $s) => $q->whereHas('user', fn ($u) => $u->where('name', 'like', '%' . $s . '%')))
            ->get();

        if ($records->isEmpty()) {
            return collect();
        }

        $metrics = $this->metricsFor($records);

        $rows = $records->map(function (IpcrV2Record $r) use ($metrics) {
            $m = $metrics[$r->id];
            [$level, $reasons] = $this->attention($r, $m);

            return [
                'id'                => $r->id,
                'user_id'           => $r->user_id,
                'division_id'       => $r->user?->division_id,
                'office_id'         => $r->user?->office_id,
                'name'              => $r->user?->name,
                'position'          => $r->user?->position,
                'period'            => $r->period?->label,
                'status'            => $r->status,
                'target_approved_at' => $r->target_approved_at?->toDateString(),
                'period_elapsed_pct' => $m['elapsed_pct'],
                'items'             => $m['items'],
                'items_with_entries' => $m['items_with_entries'],
                'entries'           => $m['entries'],
                'activity'          => $m['activity'],
                'last_entry'        => $m['last_entry'],
                'days_since_entry'  => $m['days_since_entry'],
                'submissions'       => $m['submissions'],
                'committee_posts'   => $m['committee_posts'],
                'last_activity'     => $m['last_activity'],
                'days_since_activity' => $m['days_since_activity'],
                'unlinked_entries'  => $m['unlinked'],
                'milestones_total'  => $m['ms_total'],
                'milestones_done'   => $m['ms_done'],
                'milestones_overdue' => $m['ms_overdue'],
                'oldest_overdue_days' => $m['ms_oldest_overdue_days'],
                'reports_awaiting'  => $m['rp_awaiting'],
                'reports_overdue'   => $m['rp_overdue'],
                'last_report'       => $m['rp_last'],
                'flags_behind'      => $m['flag_behind'],
                'flags_at_risk'     => $m['flag_at_risk'],
                'coaching_count'    => $m['coaching_count'],
                'last_coaching'     => $m['last_coaching'],
                'attention'         => $level,
                'reasons'           => $reasons,
            ];
        });

        if ($filter = $filters['attention'] ?? null) {
            $rows = $rows->where('attention', $filter);
        }

        $rank = [self::ATTENTION_HIGH => 0, self::ATTENTION_WATCH => 1, self::ATTENTION_OK => 2];

        return $rows->sortBy([
            fn ($a, $b) => $rank[$a['attention']] <=> $rank[$b['attention']],
            fn ($a, $b) => strcasecmp((string) $a['name'], (string) $b['name']),
        ])->values();
    }

    /**
     * Unit roll-up of the same rows: by division for campus-wide viewers, otherwise by office. Lagging units first.
     * Returns [] when everyone falls into a single group (a roll-up of one is just the list).
     *
     * @return array<int, array{label: string, total: int, ok: int, watch: int, high: int, pct_ok: int, reports_overdue: int, milestones_overdue: int, no_activity: int}>
     */
    public function rollup(Collection $rows, User $viewer): array
    {
        $byDivision = $this->isCampusWide($viewer);
        $key        = $byDivision ? 'division_id' : 'office_id';
        $names      = $byDivision
            ? Division::whereIn('id', $rows->pluck('division_id')->filter()->unique())->pluck('division_name', 'id')
            : Office::whereIn('id', $rows->pluck('office_id')->filter()->unique())->pluck('name', 'id');

        $groups = $rows->groupBy(fn ($r) => $r[$key] ?? 0);
        if ($groups->count() < 2) {
            return [];
        }

        return $groups->map(function (Collection $g, $id) use ($names, $byDivision) {
            $total = $g->count();

            return [
                'label'              => $id ? ($names[$id] ?? '—') : ($byDivision ? 'No division' : 'No unit'),
                'total'              => $total,
                'ok'                 => $g->where('attention', self::ATTENTION_OK)->count(),
                'watch'              => $g->where('attention', self::ATTENTION_WATCH)->count(),
                'high'               => $g->where('attention', self::ATTENTION_HIGH)->count(),
                'pct_ok'             => (int) round($g->where('attention', self::ATTENTION_OK)->count() / max(1, $total) * 100),
                'reports_overdue'    => (int) $g->sum('reports_overdue'),
                'milestones_overdue' => (int) $g->sum('milestones_overdue'),
                'no_activity'        => $g->where('activity', 0)->count(),
            ];
        })->sortBy([['pct_ok', 'asc'], ['label', 'asc']])->values()->all();
    }

    /** @return array{high: int, watch: int, ok: int, total: int} */
    public function summarize(Collection $rows): array
    {
        return [
            'high'  => $rows->where('attention', self::ATTENTION_HIGH)->count(),
            'watch' => $rows->where('attention', self::ATTENTION_WATCH)->count(),
            'ok'    => $rows->where('attention', self::ATTENTION_OK)->count(),
            'total' => $rows->count(),
        ];
    }

    /**
     * Derived attention level + human reasons. Thresholds are deliberately simple and explained in the UI.
     *
     * @return array{0: string, 1: array<int, string>}
     */
    public function attention(IpcrV2Record $r, array $m): array
    {
        $reasons = [];
        $level   = self::ATTENTION_OK;
        $bump    = function (string $to) use (&$level) {
            $order = [self::ATTENTION_OK => 0, self::ATTENTION_WATCH => 1, self::ATTENTION_HIGH => 2];
            if ($order[$to] > $order[$level]) {
                $level = $to;
            }
        };

        $elapsed = $m['elapsed_pct'];

        if (in_array($r->status, self::PRE_APPROVAL_STATUSES, true)) {
            if ($elapsed !== null && $elapsed >= 40) {
                $bump(self::ATTENTION_HIGH);
                $reasons[] = 'Targets still not approved (' . $elapsed . '% of the monitored period)';
            } elseif ($elapsed !== null && $elapsed >= 20) {
                $bump(self::ATTENTION_WATCH);
                $reasons[] = 'Targets not yet approved (' . $elapsed . '% of the monitored period)';
            }

            return [$level, $reasons];
        }

        if ($m['items'] === 0) {
            $bump(self::ATTENTION_WATCH);
            $reasons[] = 'No items on this IPCR';

            return [$level, $reasons];
        }

        if ($m['activity'] === 0) {
            if ($elapsed !== null && $elapsed >= 25) {
                $bump(self::ATTENTION_HIGH);
                $reasons[] = 'No accomplishment logged against any target (' . $elapsed . '% of the time since targets were approved)';
            }
        } elseif ($m['days_since_activity'] !== null) {
            if ($m['days_since_activity'] > 45) {
                $bump(self::ATTENTION_HIGH);
                $reasons[] = 'No new activity for ' . $m['days_since_activity'] . ' days';
            } elseif ($m['days_since_activity'] > 21) {
                $bump(self::ATTENTION_WATCH);
                $reasons[] = 'No new activity for ' . $m['days_since_activity'] . ' days';
            }
        }

        if ($m['ms_overdue'] > 0) {
            $days = $m['ms_oldest_overdue_days'] ?? 0;
            // Employees tick milestones off themselves, so a late one is often just un-ticked: watch first, high only when it is clearly stuck.
            $bump($m['ms_overdue'] >= 4 || $days > 30 ? self::ATTENTION_HIGH : self::ATTENTION_WATCH);
            $reasons[] = $m['ms_overdue'] . ' overdue ' . ($m['ms_overdue'] === 1 ? 'milestone' : 'milestones') . ($days > 0 ? ' (oldest ' . $days . ' days late)' : '');
        }

        if ($m['rp_overdue'] > 0) {
            $bump($m['rp_overdue'] >= 2 ? self::ATTENTION_HIGH : self::ATTENTION_WATCH);
            $reasons[] = $m['rp_overdue'] . ' progress ' . ($m['rp_overdue'] === 1 ? 'report' : 'reports') . ' overdue' . ($m['rp_overdue_label'] ? ' (' . $m['rp_overdue_label'] . ')' : '');
        }

        if ($m['flag_behind'] > 0) {
            $bump(self::ATTENTION_HIGH);
            $reasons[] = $m['flag_behind'] . ' ' . ($m['flag_behind'] === 1 ? 'target' : 'targets') . ' flagged Behind by the supervisor';
        } elseif ($m['flag_at_risk'] > 0) {
            $bump(self::ATTENTION_WATCH);
            $reasons[] = $m['flag_at_risk'] . ' ' . ($m['flag_at_risk'] === 1 ? 'target' : 'targets') . ' flagged At risk by the supervisor';
        }

        if ($m['unlinked'] > 0) {
            $bump(self::ATTENTION_WATCH);
            $reasons[] = $m['unlinked'] . ' diary ' . ($m['unlinked'] === 1 ? 'entry is' : 'entries are') . ' not tagged to a target';
        }

        return [$level, $reasons];
    }

    /**
     * Batched metrics for many records (a handful of grouped queries, independent of record count).
     *
     * @param  Collection<int, IpcrV2Record>  $records
     * @return array<int, array>
     */
    private function metricsFor(Collection $records): array
    {
        $ids      = $records->pluck('id');
        $userIds  = $records->pluck('user_id')->unique();
        $today    = Carbon::today();

        $coreCounts    = DB::table('ipcr_v2_core_items')->whereIn('ipcr_v2_id', $ids)->groupBy('ipcr_v2_id')->selectRaw('ipcr_v2_id, COUNT(*) c')->pluck('c', 'ipcr_v2_id');
        $supportCounts = DB::table('ipcr_v2_support_items')->whereIn('ipcr_v2_id', $ids)->groupBy('ipcr_v2_id')->selectRaw('ipcr_v2_id, COUNT(*) c')->pluck('c', 'ipcr_v2_id');

        // Diary entries tagged to a target, per record, remembering which targets have any.
        $linked = [];
        foreach (['core' => ['ipcr_v2_core_items', 'ipcr_v2_core_item_id'], 'support' => ['ipcr_v2_support_items', 'ipcr_v2_support_item_id']] as $kind => [$table, $col]) {
            DB::table('accomplishments as a')
                ->join("$table as i", "i.id", '=', "a.$col")
                ->whereIn('i.ipcr_v2_id', $ids)
                ->groupBy('i.ipcr_v2_id', "a.$col")
                ->selectRaw("i.ipcr_v2_id as rid, a.$col as item_id, COUNT(*) entries, MAX(a.accomplishment_date) last_date")
                ->get()
                ->each(function ($row) use (&$linked, $kind) {
                    $cur = $linked[$row->rid] ?? ['entries' => 0, 'items' => [], 'last' => null];
                    $cur['entries'] += (int) $row->entries;
                    $cur['items'][$kind . ':' . $row->item_id] = true;
                    $cur['last'] = max(array_filter([$cur['last'], $row->last_date]) ?: [null]);
                    $linked[$row->rid] = $cur;
                });
        }

        // Activity that lives in other modules (tagged Submission Ratings, committee-board posts).
        $external = $this->external->batch($records);

        $ms = [];
        foreach (['ipcr_v2_core_items' => 'ipcr_v2_core_item_id', 'ipcr_v2_support_items' => 'ipcr_v2_support_item_id'] as $table => $col) {
            DB::table('ipcr_v2_milestones as m')
                ->join("$table as i", 'i.id', '=', "m.$col")
                ->whereIn('i.ipcr_v2_id', $ids)
                ->groupBy('i.ipcr_v2_id')
                ->selectRaw("i.ipcr_v2_id as rid, COUNT(*) total, SUM(m.status = 'done') done,
                    SUM(m.status <> 'done' AND m.due_date IS NOT NULL AND m.due_date < ?) overdue,
                    MIN(CASE WHEN m.status <> 'done' AND m.due_date IS NOT NULL AND m.due_date < ? THEN m.due_date END) oldest", [$today->toDateString(), $today->toDateString()])
                ->get()
                ->each(function ($row) use (&$ms) {
                    $cur = $ms[$row->rid] ?? ['total' => 0, 'done' => 0, 'overdue' => 0, 'oldest' => null];
                    $cur['total']   += (int) $row->total;
                    $cur['done']    += (int) $row->done;
                    $cur['overdue'] += (int) $row->overdue;
                    $cur['oldest']   = min(array_filter([$cur['oldest'], $row->oldest]) ?: [null]);
                    $ms[$row->rid]   = $cur;
                });
        }

        $reportsByRecord = IpcrV2ProgressReport::whereIn('ipcr_v2_id', $ids)
            ->get(['id', 'ipcr_v2_id', 'cycle_key', 'status', 'cycle_end'])
            ->groupBy('ipcr_v2_id');

        // Latest supervisor flag per item = the flag from the report with the most recent cycle that has one.
        $latestFlags = [];
        DB::table('ipcr_v2_progress_reviews as v')
            ->join('ipcr_v2_progress_reports as p', 'p.id', '=', 'v.progress_report_id')
            ->whereIn('p.ipcr_v2_id', $ids)
            ->orderBy('p.cycle_end')
            ->get(['p.ipcr_v2_id as rid', 'v.ipcr_v2_core_item_id as core', 'v.ipcr_v2_support_item_id as support', 'v.flag'])
            ->each(function ($row) use (&$latestFlags) {
                $latestFlags[$row->rid][$row->core ? 'core:' . $row->core : 'support:' . $row->support] = $row->flag; // later cycles overwrite earlier
            });

        $coaching = DB::table('ipcr_v2_coaching_sessions')->whereIn('ipcr_v2_id', $ids)->groupBy('ipcr_v2_id')
            ->selectRaw('ipcr_v2_id, COUNT(*) c, MAX(meeting_date) last_date')->get()->keyBy('ipcr_v2_id');

        // Unlinked diary entries per user; the period window is applied per record below.
        $unlinkedRows = DB::table('accomplishments')
            ->whereIn('user_id', $userIds)
            ->whereNull('ipcr_plan_id')->whereNull('ipcr_v2_core_item_id')->whereNull('ipcr_v2_support_item_id')
            ->get(['user_id', 'accomplishment_date'])
            ->groupBy('user_id');

        $out = [];
        foreach ($records as $r) {
            $start = $r->period?->start_date;
            $end   = $r->period?->end_date;

            // "How far in" is measured from when the employee could actually have started: not before monitoring went
            // live for the period, and — once targets are approved — not before the approval. Otherwise anyone approved
            // late (or in a period that was already months old at launch) would be flagged on day one.
            $elapsed = null;
            if ($start && $end && $end->gt($start)) {
                $from = $start->copy()->startOfDay();
                if ($r->period?->progress_reports_start && $r->period->progress_reports_start->gt($from)) {
                    $from = $r->period->progress_reports_start->copy()->startOfDay();
                }
                if ($r->target_approved_at && ! in_array($r->status, self::PRE_APPROVAL_STATUSES, true) && $r->target_approved_at->copy()->startOfDay()->gt($from)) {
                    $from = $r->target_approved_at->copy()->startOfDay();
                }
                $elapsed = $from->gte($end)
                    ? 100
                    : (int) max(0, min(100, round($from->diffInDays($today, false) / max(1, $from->diffInDays($end)) * 100)));
            }

            $unlinked = ($unlinkedRows[$r->user_id] ?? collect())->filter(function ($e) use ($start, $end) {
                $d = Carbon::parse($e->accomplishment_date);

                return (! $start || $d->gte($start->copy()->startOfDay())) && (! $end || $d->lte($end->copy()->endOfDay()));
            })->count();

            $cycles  = $this->reports->cycles($r, ($reportsByRecord[$r->id] ?? collect())->keyBy('cycle_key'), $today);
            $overdue = $cycles->where('state', IpcrV2ProgressReportService::STATE_OVERDUE);
            $lastRep = $cycles->filter(fn ($c) => $c['report'])->last();
            $flags   = collect($latestFlags[$r->id] ?? []);

            $lastEntry = $linked[$r->id]['last'] ?? null;

            $ext          = $external[$r->id] ?? ['items' => [], 'submissions' => 0, 'posts' => 0, 'last' => null];
            $activeItems  = array_keys(($linked[$r->id]['items'] ?? []) + array_filter($ext['items'], fn ($v) => $v['submissions'] + $v['posts'] > 0));
            $diaryEntries = $linked[$r->id]['entries'] ?? 0;
            $lastActivity = collect([$lastEntry ? Carbon::parse($lastEntry)->toDateString() : null, $ext['last']])->filter()->max();

            $out[$r->id] = [
                'items'              => (int) ($coreCounts[$r->id] ?? 0) + (int) ($supportCounts[$r->id] ?? 0),
                'items_with_entries' => count($activeItems),
                'entries'            => $diaryEntries,
                'submissions'        => $ext['submissions'],
                'committee_posts'    => $ext['posts'],
                'activity'           => $diaryEntries + $ext['submissions'] + $ext['posts'],
                'last_activity'      => $lastActivity,
                'days_since_activity' => $lastActivity ? (int) Carbon::parse($lastActivity)->diffInDays($today) : null,
                'last_entry'         => $lastEntry ? Carbon::parse($lastEntry)->toDateString() : null,
                'days_since_entry'   => $lastEntry ? (int) Carbon::parse($lastEntry)->diffInDays($today) : null,
                'unlinked'           => $unlinked,
                'ms_total'           => $ms[$r->id]['total'] ?? 0,
                'ms_done'            => $ms[$r->id]['done'] ?? 0,
                'ms_overdue'         => $ms[$r->id]['overdue'] ?? 0,
                'ms_oldest_overdue_days' => isset($ms[$r->id]['oldest']) ? (int) Carbon::parse($ms[$r->id]['oldest'])->diffInDays($today) : null,
                'rp_awaiting'        => $cycles->whereIn('state', [IpcrV2ProgressReportService::STATE_SUBMITTED])->count(),
                'rp_overdue'         => $overdue->count(),
                'rp_overdue_label'   => $overdue->pluck('label')->take(2)->implode(', '),
                'rp_last'            => $lastRep['label'] ?? null,
                'flag_behind'        => $flags->filter(fn ($f) => $f === 'behind')->count(),
                'flag_at_risk'       => $flags->filter(fn ($f) => $f === 'at_risk')->count(),
                'coaching_count'     => (int) ($coaching[$r->id]->c ?? 0),
                'last_coaching'      => isset($coaching[$r->id]) ? Carbon::parse($coaching[$r->id]->last_date)->toDateString() : null,
                'elapsed_pct'        => $elapsed,
            ];
        }

        return $out;
    }
}
