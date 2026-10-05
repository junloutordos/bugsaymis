<?php

namespace App\Services\Reports\Definitions\Hr;

use App\Models\User;
use App\Services\Reports\ReportCategory;
use App\Services\Reports\ReportDefinition;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class BirthdaysRetirementReport extends ReportDefinition
{
    private const RETIREMENT_AGE = 65;

    public function key(): string { return 'hr-birthdays-retirement'; }
    public function title(): string { return 'Birthdays & Retirement Forecast'; }
    public function description(): string { return 'Birthdays in a chosen month and employees reaching age 65 soon.'; }
    public function category(): string { return ReportCategory::HR; }
    public function usesDateRange(): bool { return false; }

    public function filters(): array
    {
        $months = array_map(fn ($m) => ['value' => $m, 'label' => Carbon::create(2026, $m, 1)->format('F')], range(1, 12));

        return [
            ['name' => 'month', 'label' => 'Birthday month', 'type' => 'select', 'default' => (int) now()->format('n'),
                'rules' => ['nullable', 'integer', 'between:1,12'], 'options' => $months],
            ['name' => 'retire_months', 'label' => 'Retiring within', 'type' => 'select', 'default' => 24,
                'rules' => ['nullable', 'integer', 'in:6,12,24,36'],
                'options' => [['value' => 6, 'label' => '6 months'], ['value' => 12, 'label' => '12 months'], ['value' => 24, 'label' => '24 months'], ['value' => 36, 'label' => '36 months']]],
        ];
    }

    public function columns(): array
    {
        return [
            ['key' => 'name', 'label' => 'Name', 'format' => 'text'],
            ['key' => 'division', 'label' => 'Division', 'format' => 'text'],
            ['key' => 'event', 'label' => 'Event', 'format' => 'text'],
            ['key' => 'event_date', 'label' => 'Date', 'format' => 'date'],
            ['key' => 'age', 'label' => 'Age', 'format' => 'int'],
        ];
    }

    public function rows(array $filters, User $viewer): Collection
    {
        $month = (int) $filters['month'];
        $today = now()->startOfDay();
        $horizon = $today->copy()->addMonths((int) $filters['retire_months']);

        $people = HrPeople::query($viewer, $filters['division_id'])->whereNotNull('pds_personal_info.date_of_birth')->get();

        $rows = collect();
        foreach ($people as $u) {
            $dob = Carbon::parse($u->dob);
            $division = HrPeople::divisionLabel($u);

            if ((int) $dob->format('n') === $month) {
                $date = $this->onYear($dob, (int) $today->format('Y'));
                $rows->push(['name' => $u->name, 'division' => $division, 'event' => 'Birthday',
                    'event_date' => $date->format('Y-m-d'), 'age' => $date->year - $dob->year]);
            }

            $retires = $this->onYear($dob, $dob->year + self::RETIREMENT_AGE);
            if ($retires->betweenIncluded($today, $horizon)) {
                $rows->push(['name' => $u->name, 'division' => $division, 'event' => 'Turns '.self::RETIREMENT_AGE.' (compulsory retirement)',
                    'event_date' => $retires->format('Y-m-d'), 'age' => self::RETIREMENT_AGE]);
            }
        }

        return $rows->sortBy('event_date')->values();
    }

    public function summary(Collection $rows): array
    {
        return [
            ['label' => 'Birthdays', 'value' => $rows->where('event', 'Birthday')->count(), 'format' => 'int'],
            ['label' => 'Reaching 65', 'value' => $rows->where('event', '!=', 'Birthday')->count(), 'format' => 'int'],
        ];
    }

    /** The dob's month/day in the given year; 29 Feb becomes 28 Feb in non-leap years. */
    private function onYear(Carbon $dob, int $year): Carbon
    {
        $first = Carbon::create($year, $dob->month, 1)->startOfDay();

        return $first->day(min($dob->day, $first->daysInMonth));
    }
}
