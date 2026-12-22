<?php

namespace App\Services\IPCRV2;

use App\Models\IPCRRatingPeriod;
use App\Models\IPCRV2\IpcrV2Record;

class IpcrV2SummaryService
{
    public function __construct(
        private StrategicFunctionService $strategic = new StrategicFunctionService(),
        private IpcrV2RatingService $rating = new IpcrV2RatingService()
    ) {}

    public function buildRows(IpcrV2Record $record): array
    {
        $record->loadMissing(['coreItems.employeeFunction', 'supportItems.employeeFunction']);

        return [
            'strategic' => $this->strategicRows($record->period),
            'core' => $this->functionRows($record->coreItems),
            'support' => $this->functionRows($record->supportItems),
        ];
    }

    /**
     * One summary row per underlying Core/Support Function, averaging
     * across its materialized items when it's tagged to multiple WDPs —
     * the item tables above show the per-WDP breakdown, but the Rating
     * Summary (screen and print) reports at the function level, same as
     * v1. Items with no employee_function_id (e.g. ad-hoc rows with no
     * linked function) are never merged with each other.
     *
     * Every committee seat is a function of its own, so a person with many committees would get a line per
     * committee: all of them are folded into ONE "Committee Assignments (N)" row, weighted by item weight (the same
     * rule the final rating uses), sitting where the first committee was. The item tables above still list each one.
     */
    private function functionRows($items): array
    {
        $rows = [];
        $groupIndexByFunctionId = [];
        $committeeKey = null;

        foreach ($items as $item) {
            $functionId = $item->employee_function_id;
            $isCommittee = str_starts_with((string) $item->employeeFunction?->sync_source_key, 'committee_assignment:');

            $key = match (true) {
                $isCommittee => $committeeKey,
                $functionId !== null && isset($groupIndexByFunctionId[$functionId]) => $groupIndexByFunctionId[$functionId],
                default => null,
            };

            if ($key === null) {
                $rows[] = ['label' => $isCommittee ? 'Committee Assignments' : $item->label, 'items' => collect(), 'committee' => $isCommittee];
                $key = array_key_last($rows);
                if ($isCommittee) {
                    $committeeKey = $key;
                } elseif ($functionId !== null) {
                    $groupIndexByFunctionId[$functionId] = $key;
                }
            }

            $rows[$key]['items']->push($item);
        }

        $built = collect($rows)->map(function ($row) {
            if ($row['committee']) {
                return $this->committeeRow($row['items']);
            }

            $avg = fn ($field) => $row['items']->pluck($field)->filter(fn ($v) => $v !== null)->avg();
            $average = $avg('row_average');

            return [
                'label' => $row['label'],
                'quality' => $avg('quality_rating'),
                'efficiency' => $avg('efficiency_rating'),
                'timeliness' => $avg('timeliness_rating'),
                'average' => $average,
                'equivalent' => $this->rating->adjectivalRating($average !== null ? (float) $average : null),
            ];
        })->values()->all();

        // A column that applies to none of a line's rows reads N/A rather than blank.
        foreach ($built as $index => $line) {
            foreach (['quality', 'efficiency', 'timeliness'] as $column) {
                if ($line[$column] === null && $rows[$index]['items']->every(fn ($i) => in_array($column, $i->off_columns ?? [], true))) {
                    $built[$index][$column] = 'N/A';
                }
            }
        }

        return $built;
    }

    private function committeeRow($items): array
    {
        $average = $this->weightedAverage($items, 'row_average');
        $count = $items->pluck('employee_function_id')->filter()->unique()->count() ?: $items->count();

        return [
            'label' => "Committee Assignments ({$count})",
            'quality' => $this->weightedAverage($items, 'quality_rating'),
            'efficiency' => $this->weightedAverage($items, 'efficiency_rating'),
            'timeliness' => $this->weightedAverage($items, 'timeliness_rating'),
            'average' => $average,
            'equivalent' => $this->rating->adjectivalRating($average),
        ];
    }

    /** Weighted by each item's weight when every rated item has one, otherwise a plain average (as IpcrV2RatingService does). */
    private function weightedAverage($items, string $field): ?float
    {
        $rated = $items->filter(fn ($i) => $i->{$field} !== null);
        if ($rated->isEmpty()) {
            return null;
        }

        $weight = (float) $rated->sum('weight_percent');
        if ($rated->contains(fn ($i) => $i->weight_percent === null) || $weight <= 0) {
            return round((float) $rated->avg($field), 2);
        }

        return round($rated->sum(fn ($i) => (float) $i->{$field} * (float) $i->weight_percent) / $weight, 2);
    }

    private function strategicRows(?IPCRRatingPeriod $period): array
    {
        return $this->strategic->currentIndicators($period)
            ->groupBy(fn ($i) => $i->agencyOutcome?->outcome ?? '—')
            ->map(function ($indicators, $programLabel) {
                $average = $indicators->pluck('rating_average')->filter(fn ($v) => $v !== null)->avg();

                return [
                    'label' => $programLabel,
                    'quality' => $indicators->pluck('rating_quality')->filter(fn ($v) => $v !== null)->avg(),
                    'efficiency' => $indicators->pluck('rating_efficiency')->filter(fn ($v) => $v !== null)->avg(),
                    'timeliness' => $indicators->pluck('rating_timeliness')->filter(fn ($v) => $v !== null)->avg(),
                    'average' => $average,
                    'equivalent' => $this->rating->adjectivalRating($average ? (float) $average : null),
                ];
            })
            ->values()
            ->all();
    }
}
