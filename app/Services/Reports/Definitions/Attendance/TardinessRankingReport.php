<?php

namespace App\Services\Reports\Definitions\Attendance;

use App\Models\User;
use Illuminate\Support\Collection;

class TardinessRankingReport extends DtrReport
{
    public function key(): string { return 'attendance-tardiness-ranking'; }
    public function title(): string { return 'Tardiness & Undertime Ranking'; }
    public function description(): string { return 'Employees ranked by total late and undertime minutes in the period.'; }

    public function filters(): array
    {
        return [[
            'name' => 'top', 'label' => 'Show top', 'type' => 'select', 'default' => 25,
            'rules' => ['nullable', 'integer', 'in:10,25,50,100'],
            'options' => [['value' => 10, 'label' => '10'], ['value' => 25, 'label' => '25'], ['value' => 50, 'label' => '50'], ['value' => 100, 'label' => '100']],
        ]];
    }

    public function columns(): array
    {
        return [
            ['key' => 'rank', 'label' => '#', 'format' => 'int'],
            ['key' => 'name', 'label' => 'Employee', 'format' => 'text'],
            ['key' => 'division', 'label' => 'Division', 'format' => 'text'],
            ['key' => 'late_days', 'label' => 'Days late', 'format' => 'int'],
            ['key' => 'late_minutes', 'label' => 'Late (min)', 'format' => 'minutes'],
            ['key' => 'undertime_minutes', 'label' => 'Undertime (min)', 'format' => 'minutes'],
            ['key' => 'total_minutes', 'label' => 'Total (min)', 'format' => 'minutes'],
        ];
    }

    public function rows(array $filters, User $viewer): Collection
    {
        $agg = $this->dtr($filters, $viewer)
            ->selectRaw('dtr_records.user_id,
                SUM(late_minutes > 0) AS late_days,
                COALESCE(SUM(late_minutes), 0) AS late_minutes,
                COALESCE(SUM(undertime_minutes), 0) AS undertime_minutes')
            ->groupBy('dtr_records.user_id')
            ->get()
            ->filter(fn ($r) => ($r->late_minutes + $r->undertime_minutes) > 0);

        $people = $this->people($agg->pluck('user_id'));

        return $agg->map(fn ($r) => [
            'name'              => $people[$r->user_id]->name,
            'division'          => $this->divisionLabel($people[$r->user_id]),
            'late_days'         => (int) $r->late_days,
            'late_minutes'      => (int) $r->late_minutes,
            'undertime_minutes' => (int) $r->undertime_minutes,
            'total_minutes'     => (int) $r->late_minutes + (int) $r->undertime_minutes,
        ])
            ->sortByDesc('total_minutes')->take((int) $filters['top'])->values()
            ->map(fn ($r, $i) => ['rank' => $i + 1] + $r);
    }

    public function summary(Collection $rows): array
    {
        return [
            ['label' => 'Employees listed', 'value' => $rows->count(), 'format' => 'int'],
            ['label' => 'Total minutes', 'value' => $rows->sum('total_minutes'), 'format' => 'minutes'],
        ];
    }

    public function chart(Collection $rows): ?array
    {
        $top = $rows->take(10);

        return $top->isEmpty() ? null : [
            'type' => 'bar',
            'labels' => $top->pluck('name')->all(),
            'datasets' => [['label' => 'Total late + undertime minutes', 'data' => $top->pluck('total_minutes')->all()]],
        ];
    }
}
