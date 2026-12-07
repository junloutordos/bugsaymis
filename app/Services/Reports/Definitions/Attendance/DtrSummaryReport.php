<?php

namespace App\Services\Reports\Definitions\Attendance;

use App\Models\User;
use Illuminate\Support\Collection;

class DtrSummaryReport extends DtrReport
{
    public function key(): string { return 'attendance-dtr-summary'; }
    public function title(): string { return 'Monthly DTR Summary'; }
    public function description(): string { return 'Days present, absent and on leave, with late, undertime and overtime minutes per employee.'; }

    public function columns(): array
    {
        return [
            ['key' => 'name', 'label' => 'Employee', 'format' => 'text'],
            ['key' => 'division', 'label' => 'Division', 'format' => 'text'],
            ['key' => 'days_present', 'label' => 'Days present', 'format' => 'decimal'],
            ['key' => 'days_absent', 'label' => 'Days absent', 'format' => 'int'],
            ['key' => 'days_on_leave', 'label' => 'Days on leave', 'format' => 'int'],
            ['key' => 'late_minutes', 'label' => 'Late (min)', 'format' => 'minutes'],
            ['key' => 'undertime_minutes', 'label' => 'Undertime (min)', 'format' => 'minutes'],
            ['key' => 'overtime_minutes', 'label' => 'Overtime (min)', 'format' => 'minutes'],
        ];
    }

    public function rows(array $filters, User $viewer): Collection
    {
        $agg = $this->dtr($filters, $viewer)
            ->selectRaw("dtr_records.user_id,
                SUM(CASE WHEN attendance_status IN ('present','wfh','on_official_business','on_study_leave') THEN 1 WHEN attendance_status = 'half_day' THEN 0.5 ELSE 0 END) AS days_present,
                SUM(attendance_status = 'absent') AS days_absent,
                SUM(attendance_status = 'on_leave') AS days_on_leave,
                COALESCE(SUM(late_minutes), 0) AS late_minutes,
                COALESCE(SUM(undertime_minutes), 0) AS undertime_minutes,
                COALESCE(SUM(overtime_minutes), 0) AS overtime_minutes")
            ->groupBy('dtr_records.user_id')
            ->get();

        $people = $this->people($agg->pluck('user_id'));

        return $agg->map(fn ($r) => [
            'name'              => $people[$r->user_id]->name,
            'division'          => $this->divisionLabel($people[$r->user_id]),
            'days_present'      => (float) $r->days_present,
            'days_absent'       => (int) $r->days_absent,
            'days_on_leave'     => (int) $r->days_on_leave,
            'late_minutes'      => (int) $r->late_minutes,
            'undertime_minutes' => (int) $r->undertime_minutes,
            'overtime_minutes'  => (int) $r->overtime_minutes,
        ])->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->values();
    }

    public function summary(Collection $rows): array
    {
        return [
            ['label' => 'Employees', 'value' => $rows->count(), 'format' => 'int'],
            ['label' => 'Absent days', 'value' => $rows->sum('days_absent'), 'format' => 'int'],
            ['label' => 'Late (min)', 'value' => $rows->sum('late_minutes'), 'format' => 'minutes'],
            ['label' => 'Overtime (min)', 'value' => $rows->sum('overtime_minutes'), 'format' => 'minutes'],
        ];
    }

    public function chart(Collection $rows): ?array
    {
        $top = $rows->sortByDesc('late_minutes')->take(10)->filter(fn ($r) => $r['late_minutes'] > 0);

        return $top->isEmpty() ? null : [
            'type' => 'bar',
            'labels' => $top->pluck('name')->values()->all(),
            'datasets' => [['label' => 'Late minutes (top 10)', 'data' => $top->pluck('late_minutes')->values()->all()]],
        ];
    }
}
