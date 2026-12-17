<?php

namespace App\Services\HR;

use App\Models\Division;
use App\Models\HR\LeaveApplication;
use App\Models\HR\LeaveRecall;
use App\Models\HR\LeaveType;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;

/** What the Leave Monitor page shows: approved leave in a 30-day window plus recalls, scoped to the campus or the viewer's divisions. */
class LeaveMonitorService
{
    public const WINDOW_DAYS = 30;
    private const HISTORY_LIMIT = 40;

    public function __construct(private LeaveRecallService $recalls) {}

    /** Campus-wide for the Director, Administrators and holders of hr.leave.monitor.view; a Division Chief sees their own divisions. */
    public function scopeFor(User $viewer): array
    {
        $chiefDivisionIds = Division::where('division_chief_id', $viewer->id)->pluck('id')->all();

        if (OcdCancellationScope::isOcd($viewer) || $viewer->isSuperAdmin() || $viewer->hasPermission('hr.leave.monitor.view')) {
            return ['type' => 'campus', 'label' => 'Whole campus', 'division_ids' => null, 'chief_division_ids' => $chiefDivisionIds];
        }
        if ($chiefDivisionIds) {
            $label = Division::whereIn('id', $chiefDivisionIds)->pluck('division_name')->implode(', ');

            return ['type' => 'division', 'label' => $label, 'division_ids' => $chiefDivisionIds, 'chief_division_ids' => $chiefDivisionIds];
        }

        throw new AuthorizationException('The Leave Monitor is for the Campus Director and Division Chiefs.');
    }

    /**
     * @param  array{division_id?: mixed, leave_type_id?: mixed, q?: mixed, from?: mixed}  $filters
     *
     * @throws AuthorizationException
     */
    public function forUser(User $viewer, array $filters = []): array
    {
        $scope = $this->scopeFor($viewer);
        $today = now()->startOfDay();
        $from  = $this->parseFrom($filters['from'] ?? null, $today);
        $to    = $from->copy()->addDays(self::WINDOW_DAYS - 1);
        $days  = collect(range(0, self::WINDOW_DAYS - 1))->map(fn ($i) => $from->copy()->addDays($i)->toDateString())->all();

        $payload = [
            'scope'    => ['type' => $scope['type'], 'label' => $scope['label']],
            'today'    => $today->toDateString(),
            'filters'  => ['division_id' => $filters['division_id'] ?? null, 'leave_type_id' => $filters['leave_type_id'] ?? null, 'q' => $filters['q'] ?? null, 'from' => $from->toDateString()],
            'days'     => $days,
            'kpis'     => $this->kpis($scope, $today),
            'rows'     => $this->rows($viewer, $scope, $filters, $from, $to),
            'recalls'  => $this->recallLists($viewer, $scope),
            'options'  => [
                'divisions' => Division::where('status', '<>', 'inactive')
                    ->when($scope['division_ids'] !== null, fn ($q) => $q->whereIn('id', $scope['division_ids']))
                    ->orderBy('division_name')->get(['id', 'division_name', 'acronym'])->all(),
                'types'     => LeaveType::where('is_active', true)->orderBy('sort_order')->get(['id', 'code', 'name'])->all(),
            ],
        ];
        if ($scope['type'] === 'campus') {
            $payload['divisions_breakdown'] = $this->breakdown($today);
        }

        return $payload;
    }

    private function parseFrom($value, Carbon $today): Carbon
    {
        try {
            return $value ? Carbon::parse($value)->startOfDay() : $today->copy();
        } catch (\Throwable) {
            return $today->copy();
        }
    }

    /** Approved leave that is on today or starts within a week, with its owner's division, inside the viewer's scope. */
    private function upcomingLeave(array $scope, Carbon $today): Collection
    {
        $limit = $today->copy()->addDays(7)->toDateString();

        return $this->scopedLeave($scope)
            ->where('date_from', '<=', $limit)->where('date_to', '>=', $today->toDateString())
            ->get(['leave_applications.id', 'leave_applications.user_id', 'leave_applications.dates', 'leave_applications.date_from', 'leave_applications.date_to']);
    }

    private function scopedLeave(array $scope)
    {
        return LeaveApplication::query()->where('leave_applications.status', 'approved')
            ->when($scope['division_ids'] !== null, fn ($q) => $q->whereHas('user', fn ($u) => $u->whereIn('division_id', $scope['division_ids'])));
    }

    private function kpis(array $scope, Carbon $today): array
    {
        $t = $today->toDateString();
        $week = $today->copy()->addDays(7)->toDateString();
        $leaves = $this->upcomingLeave($scope, $today);

        $onToday = $leaves->filter(fn ($l) => in_array($t, $l->leaveDates(), true))->count();
        $starting = $leaves->filter(function ($l) use ($t, $week) {
            $first = $l->leaveDates()[0] ?? null;

            return $first !== null && $first > $t && $first <= $week;
        })->count();

        $recalls = LeaveRecall::query()->when($scope['division_ids'] !== null, fn ($q) => $q->whereHas('leaveApplication.user', fn ($u) => $u->whereIn('division_id', $scope['division_ids'])));

        return [
            'on_leave_today'      => $onToday,
            'starting_7_days'     => $starting,
            'recalls_pending'     => (clone $recalls)->where('status', LeaveRecall::STATUS_RECOMMENDED)->count(),
            'recalled_this_month' => (clone $recalls)->where('status', LeaveRecall::STATUS_APPROVED)
                ->whereBetween('decided_at', [$today->copy()->startOfMonth(), $today->copy()->endOfMonth()->endOfDay()])->count(),
        ];
    }

    private function breakdown(Carbon $today): array
    {
        $t = $today->toDateString();
        $week = $today->copy()->addDays(7)->toDateString();
        $leaves = $this->upcomingLeave(['division_ids' => null], $today)->load('user:id,division_id');
        $pending = LeaveRecall::where('status', LeaveRecall::STATUS_RECOMMENDED)->with('leaveApplication.user:id,division_id')->get()->groupBy(fn ($r) => $r->leaveApplication?->user?->division_id);

        return Division::where('status', '<>', 'inactive')->orderBy('division_name')->get(['id', 'division_name', 'acronym'])->map(function ($d) use ($leaves, $pending, $t, $week) {
            $mine = $leaves->filter(fn ($l) => $l->user?->division_id === $d->id);

            return [
                'id' => $d->id, 'name' => $d->division_name, 'acronym' => $d->acronym,
                'on_leave_today'  => $mine->filter(fn ($l) => in_array($t, $l->leaveDates(), true))->count(),
                'upcoming_7'      => $mine->filter(fn ($l) => ($f = $l->leaveDates()[0] ?? null) !== null && $f > $t && $f <= $week)->count(),
                'recalls_pending' => ($pending[$d->id] ?? collect())->count(),
            ];
        })->values()->all();
    }

    private function rows(User $viewer, array $scope, array $filters, Carbon $from, Carbon $to): array
    {
        $chiefIds = $scope['chief_division_ids'];
        $fromS = $from->toDateString();
        $toS = $to->toDateString();

        $leaves = $this->scopedLeave($scope)
            ->where('date_from', '<=', $toS)->where('date_to', '>=', $fromS)
            ->when($filters['leave_type_id'] ?? null, fn ($q, $v) => $q->where('leave_type_id', (int) $v))
            ->when($filters['division_id'] ?? null, fn ($q, $v) => $q->whereHas('user', fn ($u) => $u->where('division_id', (int) $v)))
            ->when($filters['q'] ?? null, fn ($q, $v) => $q->whereHas('user', fn ($u) => $u->where('name', 'like', '%'.addcslashes((string) $v, '%_\\').'%')))
            ->with(['user:id,name,division_id', 'user.roles:id,name', 'user.division:id,division_name,acronym', 'leaveType:id,code,name,recallable', 'recalls'])
            ->get();

        return $leaves->map(function (LeaveApplication $l) use ($viewer, $chiefIds, $fromS, $toS) {
            $dates = $l->leaveDates();
            $inWindow = array_values(array_filter($dates, fn ($d) => $d >= $fromS && $d <= $toS));
            if ($inWindow === []) {
                return null;
            }
            $open = $l->recalls->firstWhere('status', LeaveRecall::STATUS_RECOMMENDED);
            $recalled = $l->recalls->where('status', LeaveRecall::STATUS_APPROVED)->flatMap(fn ($r) => (array) $r->dates)->unique()->values()->all();

            return [
                'id'            => $l->id,
                'user_id'       => $l->user_id,
                'name'          => $l->user?->name,
                'division'      => $l->user?->division?->acronym ?? $l->user?->division?->division_name,
                'division_id'   => $l->user?->division_id,
                'type_code'     => $l->leaveType?->code,
                'type_name'     => $l->leaveType?->name,
                'dates'         => $dates,
                'window_dates'  => $inWindow,
                'recalled_dates' => $recalled,
                'days'          => (float) $l->days_applied,
                'recallable'    => (bool) $l->leaveType?->recallable,
                'can_recall'    => $chiefIds !== [] && $this->recalls->canRecommend($viewer, $l, $chiefIds),
                'open_recall'   => $open ? ['id' => $open->id, 'recall_no' => $open->recall_no, 'dates' => $open->dates] : null,
                'show_url'      => route('hr.leave.show', $l->id),
                'recall_url'    => route('hr.leave.recalls.store', $l->id),
            ];
        })->filter()->sortBy(fn ($r) => $r['window_dates'][0].'|'.$r['name'])->values()->all();
    }

    private function recallLists(User $viewer, array $scope): array
    {
        $base = LeaveRecall::query()
            ->with(['leaveApplication.user:id,name,division_id', 'leaveApplication.user.division:id,division_name,acronym', 'leaveApplication.leaveType:id,code,name', 'recommendedBy:id,name', 'decidedBy:id,name'])
            ->when($scope['division_ids'] !== null, fn ($q) => $q->whereHas('leaveApplication.user', fn ($u) => $u->whereIn('division_id', $scope['division_ids'])));

        $map = fn (LeaveRecall $r) => [
            'id'               => $r->id,
            'recall_no'        => $r->recall_no,
            'employee'         => $r->leaveApplication?->user?->name,
            'division'         => $r->leaveApplication?->user?->division?->acronym,
            'type_name'        => $r->leaveApplication?->leaveType?->name,
            'dates'            => $r->dates,
            'days'             => (float) $r->days,
            'exigency'         => $r->exigency,
            'status'           => $r->status,
            'recommended_by'   => $r->recommendedBy?->name,
            'recommended_at'   => $r->recommended_at?->toISOString(),
            'decided_by'       => $r->decidedBy?->name,
            'decided_at'       => $r->decided_at?->toISOString(),
            'decision_remarks' => $r->decision_remarks,
            'credits_restored' => (float) $r->credits_restored,
            'acknowledged_at'  => $r->acknowledged_at?->toISOString(),
            'can_decide'       => $r->status === LeaveRecall::STATUS_RECOMMENDED && $this->recalls->canDecide($viewer, $r),
            'can_withdraw'     => $r->status === LeaveRecall::STATUS_RECOMMENDED && $r->recommended_by === $viewer->id,
            'memo_url'         => $r->status === LeaveRecall::STATUS_APPROVED ? route('hr.leave.recalls.memo', $r->id) : null,
            'decide_url'       => route('hr.leave.recalls.decide', $r->id),
            'withdraw_url'     => route('hr.leave.recalls.withdraw', $r->id),
            'show_url'         => route('hr.leave.show', $r->leave_application_id),
        ];

        return [
            'pending' => (clone $base)->where('status', LeaveRecall::STATUS_RECOMMENDED)->oldest('recommended_at')->get()->map($map)->values()->all(),
            'history' => (clone $base)->where('status', '<>', LeaveRecall::STATUS_RECOMMENDED)->latest('updated_at')->limit(self::HISTORY_LIMIT)->get()->map($map)->values()->all(),
        ];
    }
}
