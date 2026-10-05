<?php

namespace App\Services\Reports\Definitions\Attendance;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class AbsencesReport extends DtrReport
{
    public function key(): string { return 'attendance-absences'; }
    public function title(): string { return 'Absences'; }
    public function description(): string { return 'Employees with days marked absent (leave days are excluded).'; }

    public function columns(): array
    {
        return [
            ['key' => 'name', 'label' => 'Employee', 'format' => 'text'],
            ['key' => 'division', 'label' => 'Division', 'format' => 'text'],
            ['key' => 'absent_days', 'label' => 'Days absent', 'format' => 'int'],
            ['key' => 'dates', 'label' => 'Dates', 'format' => 'text'],
        ];
    }

    public function rows(array $filters, User $viewer): Collection
    {
        $absences = $this->dtr($filters, $viewer)
            ->where('dtr_records.attendance_status', 'absent')
            ->orderBy('dtr_records.work_date')
            ->get(['dtr_records.user_id', 'dtr_records.work_date'])
            ->groupBy('user_id');

        $people = $this->people($absences->keys());

        return $absences->map(fn ($days, $userId) => [
            'name'        => $people[$userId]->name,
            'division'    => $this->divisionLabel($people[$userId]),
            'absent_days' => $days->count(),
            'dates'       => $days->map(fn ($d) => Carbon::parse($d->work_date)->format('M j'))->implode(', '),
        ])->sortByDesc('absent_days')->values();
    }

    public function summary(Collection $rows): array
    {
        return [
            ['label' => 'Employees with absences', 'value' => $rows->count(), 'format' => 'int'],
            ['label' => 'Total absent days', 'value' => $rows->sum('absent_days'), 'format' => 'int'],
        ];
    }

    public function chart(Collection $rows): ?array
    {
        $byDivision = $rows->groupBy('division')->map(fn ($g) => $g->sum('absent_days'))->sortDesc();

        return $rows->isEmpty() ? null : [
            'type' => 'bar',
            'labels' => $byDivision->keys()->all(),
            'datasets' => [['label' => 'Absent days by division', 'data' => $byDivision->values()->all()]],
        ];
    }
}
