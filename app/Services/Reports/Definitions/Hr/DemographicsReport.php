<?php

namespace App\Services\Reports\Definitions\Hr;

use App\Models\User;
use App\Services\Reports\ReportCategory;
use App\Services\Reports\ReportDefinition;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class DemographicsReport extends ReportDefinition
{
    public function key(): string { return 'hr-demographics'; }
    public function title(): string { return 'Workforce Demographics'; }
    public function description(): string { return 'Active employees by sex, age band, civil status and years of service.'; }
    public function category(): string { return ReportCategory::HR; }
    public function usesDateRange(): bool { return false; }

    public function columns(): array
    {
        return [
            ['key' => 'dimension', 'label' => 'Dimension', 'format' => 'text'],
            ['key' => 'group', 'label' => 'Group', 'format' => 'text'],
            ['key' => 'count', 'label' => 'Employees', 'format' => 'int'],
            ['key' => 'percent', 'label' => '% of workforce', 'format' => 'decimal'],
        ];
    }

    public function rows(array $filters, User $viewer): Collection
    {
        $people = HrPeople::query($viewer, $filters['division_id'])->get();

        if ($people->isEmpty()) {
            return collect();
        }

        $total = $people->count();
        $rows = collect();

        $dimensions = [
            'Sex' => [fn ($p) => $p->sex ?: 'Not recorded', ['Male', 'Female', 'Not recorded']],
            'Age band' => [fn ($p) => $this->ageBand($p->dob), ['Under 30', '30–39', '40–49', '50–59', '60 and above', 'Not recorded']],
            'Civil status' => [fn ($p) => $p->pds_civil_status ?: 'Not recorded', null],
            'Years of service' => [fn ($p) => $this->serviceBand($p->appointed_on), ['Under 5', '5–9', '10–19', '20 and above', 'Not recorded']],
        ];

        foreach ($dimensions as $dimension => [$bucket, $order]) {
            $counts = $people->countBy($bucket);
            $groups = $order ? array_values(array_filter($order, fn ($g) => $counts->has($g))) : $counts->keys()->sort()->values()->all();
            foreach ($groups as $group) {
                $rows->push([
                    'dimension' => $dimension,
                    'group'     => $group,
                    'count'     => $counts[$group],
                    'percent'   => round($counts[$group] / $total * 100, 1),
                ]);
            }
        }

        return $rows;
    }

    public function summary(Collection $rows): array
    {
        $total = $rows->where('dimension', 'Sex')->sum('count');

        return $rows->isEmpty() ? [] : [['label' => 'Active employees', 'value' => $total, 'format' => 'int']];
    }

    public function chart(Collection $rows): ?array
    {
        $age = $rows->where('dimension', 'Age band');

        return $age->isEmpty() ? null : [
            'type' => 'bar',
            'labels' => $age->pluck('group')->values()->all(),
            'datasets' => [['label' => 'Employees by age band', 'data' => $age->pluck('count')->values()->all()]],
        ];
    }

    private function ageBand(?string $dob): string
    {
        if (! $dob) {
            return 'Not recorded';
        }
        $age = Carbon::parse($dob)->age;

        return match (true) {
            $age < 30 => 'Under 30',
            $age < 40 => '30–39',
            $age < 50 => '40–49',
            $age < 60 => '50–59',
            default   => '60 and above',
        };
    }

    private function serviceBand(?string $appointed): string
    {
        if (! $appointed) {
            return 'Not recorded';
        }
        $years = (int) Carbon::parse($appointed)->diffInYears(now());

        return match (true) {
            $years < 5  => 'Under 5',
            $years < 10 => '5–9',
            $years < 20 => '10–19',
            default     => '20 and above',
        };
    }
}
