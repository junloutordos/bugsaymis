<?php

namespace App\Services\Reports\Definitions\Attendance;

use App\Models\User;
use Illuminate\Support\Collection;

class OvertimeReport extends DtrReport
{
    public function key(): string { return 'attendance-overtime'; }
    public function title(): string { return 'Overtime'; }
    public function description(): string { return 'Overtime minutes and hours per employee in the period.'; }

    public function columns(): array
    {
        return [
            ['key' => 'name', 'label' => 'Employee', 'format' => 'text'],
            ['key' => 'division', 'label' => 'Division', 'format' => 'text'],
            ['key' => 'days_with_overtime', 'label' => 'Days with overtime', 'format' => 'int'],
            ['key' => 'overtime_minutes', 'label' => 'Minutes', 'format' => 'minutes'],
            ['key' => 'overtime_hours', 'label' => 'Hours', 'format' => 'decimal'],
        ];
    }

    public function rows(array $filters, User $viewer): Collection
    {
        $agg = $this->dtr($filters, $viewer)
            ->where('dtr_records.overtime_minutes', '>', 0)
            ->selectRaw('dtr_records.user_id, COUNT(*) AS days_with_overtime, SUM(overtime_minutes) AS overtime_minutes')
            ->groupBy('dtr_records.user_id')
            ->get();

        $people = $this->people($agg->pluck('user_id'));

        return $agg->map(fn ($r) => [
            'name'               => $people[$r->user_id]->name,
            'division'           => $this->divisionLabel($people[$r->user_id]),
            'days_with_overtime' => (int) $r->days_with_overtime,
            'overtime_minutes'   => (int) $r->overtime_minutes,
            'overtime_hours'     => round($r->overtime_minutes / 60, 2),
        ])->sortByDesc('overtime_minutes')->values();
    }

    public function summary(Collection $rows): array
    {
        return [
            ['label' => 'Employees', 'value' => $rows->count(), 'format' => 'int'],
            ['label' => 'Total hours', 'value' => $rows->sum('overtime_hours'), 'format' => 'decimal'],
        ];
    }

    public function chart(Collection $rows): ?array
    {
        $byDivision = $rows->groupBy('division')->map(fn ($g) => round($g->sum('overtime_hours'), 2))->sortDesc();

        return $rows->isEmpty() ? null : [
            'type' => 'bar',
            'labels' => $byDivision->keys()->all(),
            'datasets' => [['label' => 'Overtime hours by division', 'data' => $byDivision->values()->all()]],
        ];
    }
}
