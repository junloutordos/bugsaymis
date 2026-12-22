<?php

namespace App\Services\IPCRV2\Rating;

use App\Models\IPCRV2\IpcrV2CoreItem;
use App\Models\WorkDistributionPlan;
use App\Services\IPCRV2\IpcrV2StudentEvalService;
use Illuminate\Database\Eloquent\Model;

/** Which columns of a row are scored, what the row averages to, and where it stands. Not applicable is skipped. */
class RowScoring
{
    public const COLUMNS = ['quality', 'efficiency', 'timeliness'];

    /** The teaching rubric and what each criterion is worth, for a core row with no success indicator. */
    public const RUBRIC = ['student_feedback' => 30, 'supervisor_feedback' => 20, 'im_development' => 20, 'timeliness' => 30];

    /** @var array<int, list<string>> columns a work plan switches off */
    private array $planOff = [];

    public function __construct(private IpcrV2StudentEvalService $studentEval) {}

    public function isRubric(Model $item): bool
    {
        return $item instanceof IpcrV2CoreItem && $item->success_indicator === null;
    }

    /** @return list<string> */
    public function columns(Model $item): array
    {
        return $this->isRubric($item) ? array_keys(self::RUBRIC) : self::COLUMNS;
    }

    /** @return list<string> */
    public function applicable(Model $item): array
    {
        $off = array_merge($item->plan_na_columns ?? $this->planOff($item), $item->na_columns ?? []);

        return array_values(array_diff($this->columns($item), $off));
    }

    /**
     * Columns the row's work plan switches off. Read live until the rows are fixed at submission.
     *
     * @return list<string>
     */
    public function planOff(Model $item): array
    {
        $planId = $item->work_distribution_plan_id;
        if (! $planId || $this->isRubric($item)) {
            return [];
        }

        return $this->planOff[$planId] ??= (function () use ($planId) {
            $plan = WorkDistributionPlan::find($planId);

            return $plan ? array_values(array_filter(self::COLUMNS, fn ($c) => $plan->{"{$c}_applies"} === false)) : [];
        })();
    }

    /** @param string $prefix '' for the rater's scores, 'self_' for the employee's */
    public function average(Model $item, string $prefix = ''): ?float
    {
        $columns = $this->applicable($item);
        if ($columns === []) {
            return null;
        }

        $total = 0.0;
        $weights = 0;
        foreach ($columns as $column) {
            $score = $item->{"{$prefix}{$column}_rating"};
            if ($score === null) {
                return null;
            }
            $weight = $this->isRubric($item) ? self::RUBRIC[$column] : 1;
            $total += (float) $score * $weight;
            $weights += $weight;
        }

        return round($total / $weights, 2);
    }

    /** @return 'rated'|'not_applicable'|'na_pending'|'open' */
    public function state(Model $item): string
    {
        return match (true) {
            $item->na_confirmed_at !== null => 'not_applicable',
            $item->na_requested_by !== null => 'na_pending',
            $this->average($item) !== null => 'rated',
            default => 'open',
        };
    }
}
