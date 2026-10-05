<?php

namespace App\Services\Reports\Definitions\Leave;

use App\Models\HR\LeaveCredit;
use App\Models\User;
use App\Services\Reports\ReportCategory;
use App\Services\Reports\ReportDefinition;
use App\Services\Reports\ReportScope;
use Illuminate\Support\Collection;

class LeaveBalancesReport extends ReportDefinition
{
    public function key(): string { return 'leave-balances'; }
    public function title(): string { return 'Leave Balances'; }
    public function description(): string { return 'Vacation and sick leave balances of Plantilla employees for a year.'; }
    public function category(): string { return ReportCategory::LEAVE; }
    public function usesDateRange(): bool { return false; }

    public function filters(): array
    {
        $year = (int) now()->format('Y');

        return [[
            'name' => 'year', 'label' => 'Year', 'type' => 'select', 'default' => $year,
            'rules' => ['nullable', 'integer', 'between:2000,2100'],
            'options' => array_map(fn ($y) => ['value' => $y, 'label' => (string) $y], range($year, $year - 5)),
        ]];
    }

    public function columns(): array
    {
        return [
            ['key' => 'name', 'label' => 'Employee', 'format' => 'text'],
            ['key' => 'division', 'label' => 'Division', 'format' => 'text'],
            ['key' => 'vl_balance', 'label' => 'Vacation Leave', 'format' => 'decimal'],
            ['key' => 'sl_balance', 'label' => 'Sick Leave', 'format' => 'decimal'],
        ];
    }

    public function rows(array $filters, User $viewer): Collection
    {
        $plantilla = ReportScope::employeeIds($viewer, $filters['division_id'])->where('users.status', '<>', 'inactive')
            ->where('users.emp_category', 'like', 'Plantilla%');

        $credits = LeaveCredit::query()
            ->join('leave_types', 'leave_types.id', '=', 'leave_credits.leave_type_id')
            ->whereIn('leave_types.code', ['VL', 'SL'])
            ->where('leave_credits.year', (int) $filters['year'])
            ->whereIn('leave_credits.user_id', $plantilla)
            ->get(['leave_credits.user_id', 'leave_types.code', 'leave_credits.balance'])
            ->groupBy('user_id');

        $people = User::query()->whereIn('id', $credits->keys())->with('division:id,division_name,acronym')->get()->keyBy('id');

        return $credits->map(function ($lines, $userId) use ($people) {
            $user = $people[$userId];

            return [
                'name'       => $user->name,
                'division'   => $user->division?->acronym ?: ($user->division?->division_name ?? 'Unassigned'),
                'vl_balance' => (float) ($lines->firstWhere('code', 'VL')->balance ?? 0),
                'sl_balance' => (float) ($lines->firstWhere('code', 'SL')->balance ?? 0),
            ];
        })->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->values();
    }

    public function summary(Collection $rows): array
    {
        return [
            ['label' => 'Employees', 'value' => $rows->count(), 'format' => 'int'],
            ['label' => 'Total VL days', 'value' => $rows->sum('vl_balance'), 'format' => 'decimal'],
            ['label' => 'Total SL days', 'value' => $rows->sum('sl_balance'), 'format' => 'decimal'],
        ];
    }
}
