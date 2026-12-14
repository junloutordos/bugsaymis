<?php

namespace App\Services\HR;

use App\Models\HR\DtrRecord;
use App\Models\HR\EmployeeSchedule;
use App\Models\HR\HazardPeriodReview;
use App\Models\HR\LeaveApplication;
use Illuminate\Support\Facades\DB;

/**
 * Numbers for the Hazard Pay overview: headline tiles, how ready the period
 * is to go to the committee, and where employees fall in the rate tiers.
 */
class HazardOverviewService
{
    public function __construct(
        private HazardReviewService $reviews,
        private HazardReportService $report,
    ) {}

    public function build(string $from, string $to, string $basis = HazardPeriodReview::ACTUAL, ?string $cutOff = null): array
    {
        $sections = $this->reviews->sections($from, $to, false, $basis, $cutOff);
        $rows     = $sections['non_teaching']->merge($sections['teaching'])->values();

        $exposure = fn (array $r) => (float) ($r['low_days'] ?? $r['high_days'] ?? 0);

        $tiers = [];
        foreach ($rows as $r) {
            $column = $r['risk_level'] === 'high' ? 'High' : 'Low';
            $key    = $column.'|'.$r['rate'];
            $tiers[$key] ??= ['column' => $column, 'rate' => $r['rate'], 'count' => 0];
            $tiers[$key]['count']++;
        }
        $tiers = collect($tiers)->sortBy([['column', 'asc'], ['rate', 'asc']])->values()->all();

        return [
            'tiles' => [
                'personnel'        => $rows->count(),
                'exposure_days'    => round($rows->sum($exposure), 1),
                'average_exposure' => $rows->count() ? round($rows->sum($exposure) / $rows->count(), 1) : 0,
                'not_in_campus'    => round($rows->sum(fn ($r) => (float) $r['days_not_in_campus']), 1),
                'low'              => $rows->where('risk_level', 'low')->count(),
                'high'             => $rows->where('risk_level', 'high')->count(),
                'for_certification' => $rows->where('risk_level', 'for_certification')->count(),
                'not_certified'    => $rows->whereNull('risk_level')->count(),
            ],
            'tiers'     => $tiers,
            'readiness' => array_merge(
                $this->readiness($rows, $from, $to),
                $basis === HazardPeriodReview::ADVANCE ? $this->advanceChecks($rows, $from, $to) : [],
            ),
        ];
    }

    /** What can still move an advance computation: unapproved leaves, missing DTR, late changes. */
    private function advanceChecks($rows, string $from, string $to): array
    {
        $users    = $this->report->rosterQuery()->get(['id', 'name']);
        $nameById = $users->pluck('name', 'id');
        $leaves   = LeaveApplication::whereIn('user_id', $users->pluck('id'))
            ->where('date_from', '<=', $to)->where('date_to', '>=', $from)->get();
        $inPeriod = $leaves->filter(fn (LeaveApplication $l) => collect($l->leaveDates())->contains(fn ($d) => $d >= $from && $d <= $to));
        $names    = fn ($list) => $list->take(8)->values()->all();
        $label    = fn (LeaveApplication $l) => ($nameById[$l->user_id] ?? '—').' · '.$l->date_from->format('M j');

        $pending = $inPeriod->whereIn('status', ['pending', 'forwarded']);
        $missing = $rows->filter(fn ($r) => ($r['missing_dtr_days'] ?? 0) > 0);

        $since   = HazardPeriodReview::forPeriod($from, $to, HazardPeriodReview::ADVANCE)->value('snapshot_at');
        $changed = $since ? $inPeriod->filter(fn (LeaveApplication $l) => ($l->status === 'approved' && $l->approved_at?->gt($since))
            || $l->cancellation_decided_at?->gt($since)) : collect();

        return [
            ['key' => 'leave_pending', 'label' => 'Leaves in this period still awaiting approval', 'hint' => 'They are projected as present until approved.',
                'severity' => 'warning', 'count' => $pending->count(), 'items' => $names($pending->map($label)), 'link' => null],
            ['key' => 'missing_dtr', 'label' => 'Past working days with no DTR', 'hint' => 'They earn nothing. Generate the DTR up to the cut-off.',
                'severity' => 'blocker', 'count' => $missing->sum('missing_dtr_days'), 'items' => $names($missing->map(fn ($r) => $r['name']." ({$r['missing_dtr_days']})")), 'link' => null],
            ['key' => 'leave_changed', 'label' => 'Leaves approved or cancelled after submission', 'hint' => 'Reopen the period to include them.',
                'severity' => 'warning', 'count' => $changed->count(), 'items' => $names($changed->map($label)), 'link' => null],
        ];
    }

    /**
     * Things the committee would otherwise find out about after endorsing.
     * Each check: key, label, count, severity (blocker | warning | info), items (names, max 8).
     */
    private function readiness($rows, string $from, string $to): array
    {
        $users    = $this->report->rosterQuery()->get(['id', 'name', 'badge_id']);
        $ids      = $users->pluck('id');
        $nameById = $users->pluck('name', 'id');

        $names = fn ($collection) => $collection->take(8)->values()->all();

        $notCertified = $rows->whereNull('risk_level')->pluck('name');

        $penned = DtrRecord::whereIn('user_id', $ids)->whereBetween('work_date', [$from, $to])
            ->whereNotNull('penned_submitted_at')->whereNull('penned_reviewed_at')
            ->selectRaw('user_id, COUNT(*) as c')->groupBy('user_id')->get();

        $unlocked = DtrRecord::whereIn('user_id', $ids)->whereBetween('work_date', [$from, $to])
            ->where('is_locked', false)->distinct()->pluck('user_id');

        $gatepassNoActual = DB::table('gatepass')
            ->whereIn('badgeNumber', $users->pluck('badge_id')->filter(fn ($b) => ctype_digit((string) $b))->all())
            ->where(fn ($q) => $q->where('status', 'OCD Approved')
                ->orWhere(fn ($a) => $a->where('status', 'Approved')->where('gatepass_date', '>=', \App\Models\GatePass::APPROVED_DEDUCTS_FROM)))
            ->whereBetween('gatepass_date', [$from, $to])
            ->where('actual_timeout', '')
            ->get(['badgeNumber', 'gatepass_date']);
        $badgeToName = $users->mapWithKeys(fn ($u) => [(string) $u->badge_id => $u->name]);

        $noSchedule = $ids->diff(EmployeeSchedule::where('status', 'approved')->whereIn('user_id', $ids)->pluck('user_id'));

        $incomplete = $rows->filter(fn ($r) => ($r['incomplete_days'] ?? 0) > 0);

        $checks = [
            ['key' => 'not_certified', 'label' => 'Employees without a DOST risk-level certification', 'hint' => 'Their rate is a provisional Low-tier estimate until a level is recorded.',
                'severity' => 'blocker', 'count' => $notCertified->count(), 'items' => $names($notCertified), 'link' => 'hazard.risk-levels'],
            ['key' => 'penned', 'label' => 'Self-declared (penned) DTR entries awaiting HR review', 'hint' => 'These days earn nothing until HR approves them.',
                'severity' => 'blocker', 'count' => $penned->sum('c'), 'items' => $names($penned->map(fn ($p) => ($nameById[$p->user_id] ?? '—')." ({$p->c})")), 'link' => null],
            ['key' => 'gatepass', 'label' => 'Approved gate passes with no recorded actual time', 'hint' => 'No deduction is applied until the actual time out is recorded.',
                'severity' => 'warning', 'count' => $gatepassNoActual->count(), 'items' => $names($gatepassNoActual->map(fn ($g) => ($badgeToName[(string) $g->badgeNumber] ?? '—').' · '.$g->gatepass_date)), 'link' => null],
            ['key' => 'incomplete', 'label' => 'Days with incomplete punches', 'hint' => 'A lone time-in or time-out earns no credit.',
                'severity' => 'warning', 'count' => $incomplete->sum('incomplete_days'), 'items' => $names($incomplete->map(fn ($r) => $r['name']." ({$r['incomplete_days']})")), 'link' => null],
            ['key' => 'no_schedule', 'label' => 'Employees with no approved official time', 'hint' => 'Only the 8-hour cap can be applied; early and late time cannot be clipped.',
                'severity' => 'warning', 'count' => $noSchedule->count(), 'items' => $names($noSchedule->map(fn ($id) => $nameById[$id] ?? '—')), 'link' => null],
            ['key' => 'unlocked', 'label' => 'Employees whose DTR for the period is not yet locked', 'hint' => 'Locked DTRs cannot change after endorsement.',
                'severity' => 'info', 'count' => $unlocked->count(), 'items' => $names($unlocked->map(fn ($id) => $nameById[$id] ?? '—')), 'link' => null],
            ['key' => 'reclass', 'label' => 'Reclassifications pending (CAE attached)', 'hint' => null,
                'severity' => 'info', 'count' => $rows->where('is_reclassification_pending', true)->count(), 'items' => $names($rows->where('is_reclassification_pending', true)->pluck('name')), 'link' => null],
        ];

        return $checks;
    }
}
