<?php

namespace App\Services\Reports\Definitions\Payroll;

use App\Models\Payroll\PayrollItem;
use App\Models\User;
use App\Services\Reports\ReportCategory;
use App\Services\Reports\ReportDefinition;
use App\Services\Reports\ReportScope;
use Illuminate\Database\Eloquent\Builder;

abstract class PayrollReport extends ReportDefinition
{
    public function category(): string
    {
        return ReportCategory::PAYROLL;
    }

    public function usesDateRange(): bool
    {
        return false;
    }

    public function filters(): array
    {
        $year = (int) now()->format('Y');
        $months = [['value' => '', 'label' => 'Whole year']];
        foreach (range(1, 12) as $m) {
            $months[] = ['value' => $m, 'label' => date('F', mktime(0, 0, 0, $m, 1))];
        }

        return [
            ['name' => 'year', 'label' => 'Year', 'type' => 'select', 'default' => $year,
                'rules' => ['nullable', 'integer', 'between:2000,2100'],
                'options' => array_map(fn ($y) => ['value' => $y, 'label' => (string) $y], range($year, $year - 5))],
            ['name' => 'month', 'label' => 'Month', 'type' => 'select', 'default' => null,
                'rules' => ['nullable', 'integer', 'between:1,12'], 'options' => $months],
        ];
    }

    /** Payroll lines for the chosen year/month the viewer may see, joined to users and divisions. */
    protected function items(array $filters, User $viewer): Builder
    {
        $query = PayrollItem::query()
            ->leftJoin('users', 'users.id', '=', 'payroll_items.matched_user_id')
            ->leftJoin('divisions', 'divisions.id', '=', 'users.division_id')
            ->where('payroll_items.year', (int) $filters['year'])
            ->when($filters['month'], fn ($q, $month) => $q->where('payroll_items.month', (int) $month));

        $ids = ReportScope::divisionFilter($viewer, $filters['division_id']);
        if ($ids !== null) {
            $query->whereIn('users.division_id', $ids);
        }

        return $query;
    }
}
