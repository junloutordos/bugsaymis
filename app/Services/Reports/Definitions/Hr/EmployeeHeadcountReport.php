<?php

namespace App\Services\Reports\Definitions\Hr;

use App\Models\User;
use App\Services\Reports\ReportCategory;
use App\Services\Reports\ReportDefinition;
use App\Services\Reports\ReportScope;
use Illuminate\Support\Collection;

class EmployeeHeadcountReport extends ReportDefinition
{
    private const CATEGORIES = ['Plantilla Teaching', 'Plantilla Non-Teaching', 'COS Teaching', 'COS Non Teaching'];

    public function key(): string { return 'hr-employee-headcount'; }
    public function title(): string { return 'Employee Master & Headcount'; }
    public function description(): string { return 'Employee list with headcount by division, category and status.'; }
    public function category(): string { return ReportCategory::HR; }
    public function usesDateRange(): bool { return false; }

    public function filters(): array
    {
        return [
            [
                'name' => 'status', 'label' => 'Status', 'type' => 'select', 'default' => 'active',
                'rules' => ['nullable', 'in:active,inactive,all'],
                'options' => [['value' => 'active', 'label' => 'Active'], ['value' => 'inactive', 'label' => 'Inactive'], ['value' => 'all', 'label' => 'All']],
            ],
            [
                'name' => 'emp_category', 'label' => 'Category', 'type' => 'select', 'default' => null,
                'rules' => ['nullable', 'in:'.implode(',', self::CATEGORIES)],
                'options' => array_merge([['value' => '', 'label' => 'All categories']], array_map(fn ($c) => ['value' => $c, 'label' => $c], self::CATEGORIES)),
            ],
        ];
    }

    public function columns(): array
    {
        return [
            ['key' => 'employee_no', 'label' => 'Employee No.', 'format' => 'text'],
            ['key' => 'name', 'label' => 'Name', 'format' => 'text'],
            ['key' => 'division', 'label' => 'Division', 'format' => 'text'],
            ['key' => 'position', 'label' => 'Position', 'format' => 'text'],
            ['key' => 'category', 'label' => 'Category', 'format' => 'text'],
            ['key' => 'status', 'label' => 'Status', 'format' => 'text'],
        ];
    }

    public function rows(array $filters, User $viewer): Collection
    {
        $query = ReportScope::employees($viewer, $filters['division_id'])->with('division:id,division_name,acronym');

        if ($filters['status'] !== 'all') {
            $query->where('users.status', $filters['status']);
        }
        if ($filters['emp_category']) {
            $query->where('users.emp_category', $filters['emp_category']);
        }

        return $query->orderBy('users.name')->get()->map(fn (User $u) => [
            'employee_no' => $u->employee_no,
            'name'        => $u->name,
            'division'    => HrPeople::divisionLabel($u),
            'position'    => $u->position,
            'category'    => $u->emp_category ?: 'Uncategorized',
            'status'      => ucfirst((string) $u->status),
        ]);
    }

    public function summary(Collection $rows): array
    {
        return [
            ['label' => 'Total headcount', 'value' => $rows->count(), 'format' => 'int'],
            ['label' => 'Plantilla', 'value' => $rows->filter(fn ($r) => str_starts_with($r['category'], 'Plantilla'))->count(), 'format' => 'int'],
            ['label' => 'Contract of service', 'value' => $rows->filter(fn ($r) => str_starts_with($r['category'], 'COS'))->count(), 'format' => 'int'],
            ['label' => 'Divisions', 'value' => $rows->pluck('division')->unique()->count(), 'format' => 'int'],
        ];
    }

    public function chart(Collection $rows): ?array
    {
        $byDivision = $rows->countBy('division')->sortDesc();

        return $rows->isEmpty() ? null : [
            'type' => 'bar',
            'labels' => $byDivision->keys()->all(),
            'datasets' => [['label' => 'Headcount', 'data' => $byDivision->values()->all()]],
        ];
    }
}
