<?php

namespace App\Services\Reports\Definitions\Leave;

use App\Models\HR\LeaveApplication;
use App\Models\User;
use App\Services\Reports\ReportCategory;
use App\Services\Reports\ReportDefinition;
use App\Services\Reports\ReportScope;
use Illuminate\Support\Collection;

class LeaveSummaryReport extends ReportDefinition
{
    public function key(): string { return 'leave-summary'; }
    public function title(): string { return 'Leave Summary'; }
    public function description(): string { return 'Applications and approved days by leave type for leave starting in the period.'; }
    public function category(): string { return ReportCategory::LEAVE; }

    public function columns(): array
    {
        return [
            ['key' => 'leave_type', 'label' => 'Leave type', 'format' => 'text'],
            ['key' => 'applications', 'label' => 'Applications', 'format' => 'int'],
            ['key' => 'approved', 'label' => 'Approved', 'format' => 'int'],
            ['key' => 'pending', 'label' => 'In process', 'format' => 'int'],
            ['key' => 'rejected', 'label' => 'Rejected', 'format' => 'int'],
            ['key' => 'cancelled', 'label' => 'Cancelled', 'format' => 'int'],
            ['key' => 'days_approved', 'label' => 'Approved days', 'format' => 'decimal'],
        ];
    }

    public function rows(array $filters, User $viewer): Collection
    {
        return LeaveApplication::query()
            ->join('leave_types', 'leave_types.id', '=', 'leave_applications.leave_type_id')
            ->whereIn('leave_applications.user_id', ReportScope::employeeIds($viewer, $filters['division_id']))
            ->whereBetween('leave_applications.date_from', [$filters['date_from'], $filters['date_to']])
            ->selectRaw("leave_types.name AS leave_type,
                COUNT(*) AS applications,
                SUM(leave_applications.status = 'approved') AS approved,
                SUM(leave_applications.status IN ('pending','hr_verified','auh_verified','forwarded')) AS pending,
                SUM(leave_applications.status = 'rejected') AS rejected,
                SUM(leave_applications.status = 'cancelled') AS cancelled,
                COALESCE(SUM(CASE WHEN leave_applications.status = 'approved' THEN leave_applications.days_applied ELSE 0 END), 0) AS days_approved")
            ->groupBy('leave_types.id', 'leave_types.name')
            ->orderByDesc('applications')
            ->get()
            ->map(fn ($r) => [
                'leave_type'    => $r->leave_type,
                'applications'  => (int) $r->applications,
                'approved'      => (int) $r->approved,
                'pending'       => (int) $r->pending,
                'rejected'      => (int) $r->rejected,
                'cancelled'     => (int) $r->cancelled,
                'days_approved' => (float) $r->days_approved,
            ]);
    }

    public function summary(Collection $rows): array
    {
        return [
            ['label' => 'Applications', 'value' => $rows->sum('applications'), 'format' => 'int'],
            ['label' => 'Approved days', 'value' => $rows->sum('days_approved'), 'format' => 'decimal'],
            ['label' => 'In process', 'value' => $rows->sum('pending'), 'format' => 'int'],
        ];
    }

    public function chart(Collection $rows): ?array
    {
        $top = $rows->where('days_approved', '>', 0);

        return $top->isEmpty() ? null : [
            'type' => 'bar',
            'labels' => $top->pluck('leave_type')->values()->all(),
            'datasets' => [['label' => 'Approved days', 'data' => $top->pluck('days_approved')->values()->all()]],
        ];
    }
}
