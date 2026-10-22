<?php

namespace App\Services\Reports\Definitions\Payroll;

use App\Models\User;
use Illuminate\Support\Collection;

class DeductionsSummaryReport extends PayrollReport
{
    /** payroll_items column => label. Constants only, so safe to interpolate into SQL below. */
    private const TYPES = [
        'bir_tax'                 => 'Withholding Tax',
        'gsis_contribution'       => 'GSIS Contribution',
        'philhealth_contribution' => 'PhilHealth Contribution',
        'hdmf_contribution'       => 'Pag-IBIG Contribution',
        'lawop'                   => 'Leave Without Pay (LAWOP)',
        'gsis_salary_loan'        => 'GSIS Salary Loan',
        'gsis_policy_loan'        => 'GSIS Policy Loan',
        'gsis_consolidated_loan'  => 'GSIS Consolidated Loan',
        'gsis_emergency_loan'     => 'GSIS Emergency Loan',
        'gsis_mpl'                => 'GSIS MPL',
        'gsis_gfal'               => 'GSIS GFAL',
        'gsis_cpl'                => 'GSIS CPL',
        'gsis_mpl_lite'           => 'GSIS MPL Lite',
        'gsis_ebike_loan'         => 'GSIS E-bike Loan',
        'hdmf_salary_loan'        => 'Pag-IBIG Salary Loan',
        'hdmf_calamity'           => 'Pag-IBIG Calamity Loan',
        'hdmf_housing'            => 'Pag-IBIG Housing Loan',
        'hdmf_multipurpose'       => 'Pag-IBIG Multipurpose Loan',
        'hdmf_mp2'                => 'Pag-IBIG MP2',
        'hdmf_safe'               => 'Pag-IBIG SAFE',
        'landbank_loan'           => 'Landbank Loan',
        'credit_union'            => 'Cooperative (Credit Union)',
        'other_deductions'        => 'Other Deductions',
        'wht_hazard'              => 'Withholding Tax on Hazard Pay',
        'wht_cna'                 => 'Withholding Tax on CNA Incentive',
        'longevity_tax'           => 'Withholding Tax on Longevity Pay',
        'philhealth_differential' => 'PhilHealth Differential',
        'hdmf_additional'         => 'Pag-IBIG Additional Contribution',
        'pvp_overpayment'         => 'PVP Overpayment',
        'ob_travel_seminar'       => 'OB / Travel / Seminar Deduction',
    ];

    public function key(): string { return 'payroll-deductions-summary'; }
    public function title(): string { return 'Deductions Summary'; }
    public function description(): string { return 'Total withheld per deduction type and how many employees were affected.'; }

    public function columns(): array
    {
        return [
            ['key' => 'deduction', 'label' => 'Deduction', 'format' => 'text'],
            ['key' => 'employees', 'label' => 'Payslips affected', 'format' => 'int'],
            ['key' => 'total', 'label' => 'Total amount', 'format' => 'money'],
        ];
    }

    public function rows(array $filters, User $viewer): Collection
    {
        $selects = [];
        foreach (array_keys(self::TYPES) as $column) {
            $selects[] = "COALESCE(SUM(payroll_items.{$column}), 0) AS {$column}_total";
            $selects[] = "COALESCE(SUM(payroll_items.{$column} > 0), 0) AS {$column}_count";
        }

        $totals = $this->items($filters, $viewer)->selectRaw(implode(', ', $selects))->first();

        return collect(self::TYPES)
            ->map(fn ($label, $column) => [
                'deduction' => $label,
                'employees' => (int) ($totals->{$column.'_count'} ?? 0),
                'total'     => (float) ($totals->{$column.'_total'} ?? 0),
            ])
            ->filter(fn ($r) => $r['total'] > 0)
            ->sortByDesc('total')
            ->values();
    }

    public function summary(Collection $rows): array
    {
        return [
            ['label' => 'Total deductions', 'value' => $rows->sum('total'), 'format' => 'money'],
            ['label' => 'Deduction types', 'value' => $rows->count(), 'format' => 'int'],
        ];
    }

    public function chart(Collection $rows): ?array
    {
        $top = $rows->take(8);

        return $top->isEmpty() ? null : [
            'type' => 'bar',
            'labels' => $top->pluck('deduction')->all(),
            'datasets' => [['label' => 'Total amount', 'data' => $top->pluck('total')->all()]],
        ];
    }
}
