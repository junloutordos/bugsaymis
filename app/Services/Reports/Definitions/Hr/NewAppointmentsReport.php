<?php

namespace App\Services\Reports\Definitions\Hr;

use App\Models\User;
use App\Services\Reports\ReportCategory;
use App\Services\Reports\ReportDefinition;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class NewAppointmentsReport extends ReportDefinition
{
    public function key(): string { return 'hr-new-appointments'; }
    public function title(): string { return 'New Hires & Appointments'; }
    public function description(): string { return 'Employees whose original appointment falls within the period.'; }
    public function category(): string { return ReportCategory::HR; }

    public function columns(): array
    {
        return [
            ['key' => 'name', 'label' => 'Name', 'format' => 'text'],
            ['key' => 'division', 'label' => 'Division', 'format' => 'text'],
            ['key' => 'position', 'label' => 'Position', 'format' => 'text'],
            ['key' => 'category', 'label' => 'Category', 'format' => 'text'],
            ['key' => 'appointed_on', 'label' => 'Date appointed', 'format' => 'date'],
        ];
    }

    public function rows(array $filters, User $viewer): Collection
    {
        return HrPeople::query($viewer, $filters['division_id'])
            ->whereRaw(HrPeople::APPOINTED_SQL.' BETWEEN ? AND ?', [$filters['date_from'], $filters['date_to']])
            ->orderByRaw(HrPeople::APPOINTED_SQL)
            ->orderBy('users.name')
            ->get()
            ->map(fn (User $u) => [
                'name'         => $u->name,
                'division'     => HrPeople::divisionLabel($u),
                'position'     => $u->position,
                'category'     => $u->emp_category ?: 'Uncategorized',
                'appointed_on' => Carbon::parse($u->appointed_on)->format('Y-m-d'),
            ]);
    }

    public function summary(Collection $rows): array
    {
        return [['label' => 'New appointments', 'value' => $rows->count(), 'format' => 'int']];
    }

    public function chart(Collection $rows): ?array
    {
        if ($rows->isEmpty()) {
            return null;
        }
        $byMonth = $rows->countBy(fn ($r) => Carbon::parse($r['appointed_on'])->format('M Y'));

        return ['type' => 'bar', 'labels' => $byMonth->keys()->all(), 'datasets' => [['label' => 'Appointments', 'data' => $byMonth->values()->all()]]];
    }
}
