<?php

namespace App\Services\Reports\Definitions\Leave;

use App\Models\HR\LeaveApplication;
use App\Models\User;
use App\Services\Reports\ReportCategory;
use App\Services\Reports\ReportDefinition;
use App\Services\Reports\ReportScope;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class LeaveTurnaroundReport extends ReportDefinition
{
    private const IN_PROCESS = ['pending', 'hr_verified', 'auh_verified', 'forwarded'];

    public function key(): string { return 'leave-turnaround'; }
    public function title(): string { return 'Leave Approval Turnaround'; }
    public function description(): string { return 'Applications filed in the period, their status, and days taken to a final decision.'; }
    public function category(): string { return ReportCategory::LEAVE; }

    public function columns(): array
    {
        return [
            ['key' => 'control_no', 'label' => 'Control No.', 'format' => 'text'],
            ['key' => 'employee', 'label' => 'Employee', 'format' => 'text'],
            ['key' => 'leave_type', 'label' => 'Leave type', 'format' => 'text'],
            ['key' => 'filed_on', 'label' => 'Filed', 'format' => 'date'],
            ['key' => 'status', 'label' => 'Status', 'format' => 'text'],
            ['key' => 'decided_on', 'label' => 'Final decision', 'format' => 'date'],
            ['key' => 'days_to_decision', 'label' => 'Days to decision', 'format' => 'decimal'],
        ];
    }

    public function rows(array $filters, User $viewer): Collection
    {
        return LeaveApplication::query()
            ->with(['user:id,name', 'leaveType:id,name'])
            ->whereIn('leave_applications.user_id', ReportScope::employeeIds($viewer, $filters['division_id']))
            ->whereBetween('leave_applications.created_at', [$filters['date_from'].' 00:00:00', $filters['date_to'].' 23:59:59'])
            ->orderByDesc('leave_applications.created_at')
            ->get()
            ->map(function (LeaveApplication $l) {
                $filed = Carbon::parse($l->created_at);
                $decided = $this->decidedAt($l);

                return [
                    'control_no'       => $l->control_no,
                    'employee'         => $l->user?->name,
                    'leave_type'       => $l->leaveType?->name,
                    'filed_on'         => $filed->format('Y-m-d'),
                    'status'           => ucfirst(str_replace('_', ' ', $l->status)),
                    'decided_on'       => $decided?->format('Y-m-d'),
                    'days_to_decision' => $decided ? round(abs($decided->floatDiffInDays($filed)), 1) : null,
                    '_raw_status'      => $l->status,
                ];
            });
    }

    /** Approval time, or for a rejection the time of the stage that rejected it. */
    private function decidedAt(LeaveApplication $l): ?Carbon
    {
        if ($l->approved_at) {
            return Carbon::parse($l->approved_at);
        }
        if ($l->status !== 'rejected') {
            return null;
        }

        foreach ([['hr_officer_action', 'hr_officer_at'], ['auh_action', 'auh_at'], ['division_chief_action', 'division_chief_at'], ['approval_action', 'approved_at']] as [$action, $at]) {
            if ($l->{$action} === 'rejected' && $l->{$at}) {
                return Carbon::parse($l->{$at});
            }
        }

        return null;
    }

    public function summary(Collection $rows): array
    {
        $decided = $rows->whereNotNull('days_to_decision');

        return [
            ['label' => 'In process', 'value' => $rows->filter(fn ($r) => in_array($r['_raw_status'], self::IN_PROCESS, true))->count(), 'format' => 'int'],
            ['label' => 'Avg. days to decision', 'value' => $decided->isEmpty() ? 0 : round($decided->avg('days_to_decision'), 1), 'format' => 'decimal'],
            ['label' => 'Applications filed', 'value' => $rows->count(), 'format' => 'int'],
        ];
    }

    public function chart(Collection $rows): ?array
    {
        $byStatus = $rows->countBy('status');

        return $rows->isEmpty() ? null : [
            'type' => 'doughnut',
            'labels' => $byStatus->keys()->all(),
            'datasets' => [['label' => 'Applications', 'data' => $byStatus->values()->all()]],
        ];
    }
}
