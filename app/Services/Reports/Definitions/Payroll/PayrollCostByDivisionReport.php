<?php

namespace App\Services\Reports\Definitions\Payroll;

use App\Models\User;
use Illuminate\Support\Collection;

class PayrollCostByDivisionReport extends PayrollReport
{
    public function key(): string { return 'payroll-cost-by-division'; }
    public function title(): string { return 'Payroll Cost by Division'; }
    public function description(): string { return 'Gross earnings, deductions and net pay per division from uploaded payroll.'; }

    public function columns(): array
    {
        return [
            ['key' => 'division', 'label' => 'Division', 'format' => 'text'],
            ['key' => 'employees', 'label' => 'Employees', 'format' => 'int'],
            ['key' => 'gross', 'label' => 'Gross earnings', 'format' => 'money'],
            ['key' => 'deductions', 'label' => 'Deductions', 'format' => 'money'],
            ['key' => 'net', 'label' => 'Net pay', 'format' => 'money'],
        ];
    }

    public function rows(array $filters, User $viewer): Collection
    {
        return $this->items($filters, $viewer)
            ->selectRaw("COALESCE(divisions.division_name, NULLIF(payroll_items.office_division, ''), 'Unmatched') AS division_label,
                COUNT(DISTINCT COALESCE(CAST(payroll_items.matched_user_id AS CHAR), payroll_items.employee_name_raw)) AS employees,
                COALESCE(SUM(payroll_items.gross_earnings), 0) AS gross,
                COALESCE(SUM(payroll_items.total_deductions), 0) AS deductions,
                COALESCE(SUM(payroll_items.net_pay), 0) AS net")
            ->groupBy('division_label')
            ->orderByDesc('gross')
            ->get()
            ->map(fn ($r) => [
                'division'   => $r->division_label,
                'employees'  => (int) $r->employees,
                'gross'      => (float) $r->gross,
                'deductions' => (float) $r->deductions,
                'net'        => (float) $r->net,
            ]);
    }

    public function summary(Collection $rows): array
    {
        return [
            ['label' => 'Gross earnings', 'value' => $rows->sum('gross'), 'format' => 'money'],
            ['label' => 'Deductions', 'value' => $rows->sum('deductions'), 'format' => 'money'],
            ['label' => 'Net pay', 'value' => $rows->sum('net'), 'format' => 'money'],
        ];
    }

    public function chart(Collection $rows): ?array
    {
        return $rows->isEmpty() ? null : [
            'type' => 'bar',
            'labels' => $rows->pluck('division')->all(),
            'datasets' => [['label' => 'Gross earnings', 'data' => $rows->pluck('gross')->all()]],
        ];
    }
}
