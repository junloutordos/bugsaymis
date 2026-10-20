<?php

namespace App\Services\SCM;

/**
 * Pure computation for the SCM documents. No DB access: every formula here
 * mirrors a formula in the Excel templates and is unit-tested against them.
 */
class ScmComputeService
{
    private const RATING_ORDER = ['E', 'VG', 'NI'];

    public function trunc(float $value, int $decimals): float
    {
        $factor = 10 ** $decimals;

        // Guard binary float error (e.g. 1.526 stored as 1.52599999…).
        return floor(round($value * $factor, 6)) / $factor;
    }

    /**
     * @param  array<string,?float>  $grades   slot key => grade (null = missing)
     * @param  array<string,float>   $weights  slot key => units
     */
    public function weightedAverage(array $grades, array $weights): ?float
    {
        if ($weights === []) {
            return null;
        }

        $sum = 0.0;
        $weightSum = 0.0;
        foreach ($weights as $slot => $weight) {
            $grade = $grades[$slot] ?? null;
            if ($grade === null) {
                return null;
            }
            $sum += $grade * $weight;
            $weightSum += $weight;
        }

        return $this->trunc($sum / $weightSum, 3);
    }

    public function standing(float $unexcusedPoints, ScmRules $rules): string
    {
        if ($unexcusedPoints >= $rules->get('termination_at')) {
            return 'Termination';
        }

        return $unexcusedPoints >= $rules->get('probation_at') ? 'Probationary' : 'Good Standing';
    }

    public function qualifiesDirectorsList(?float $gwa, float $unexcusedPoints, ScmRules $rules): bool
    {
        return $gwa !== null
            && $this->trunc($gwa, 2) <= $rules->get('directors_list_gwa')   // the DL sheet shows R = TRUNC(GWA,2)
            && $unexcusedPoints <= $rules->get('max_unexcused');
    }

    public function meetsStandard(?float $gwa, float $unexcusedPoints, ScmRules $rules): bool
    {
        return $gwa !== null
            && $gwa <= $rules->get('standard_gwa')
            && $unexcusedPoints <= $rules->get('max_unexcused');
    }

    /** "2.75 or below": the threshold itself counts as low (1.0 is best, so low = numerically at or above it). */
    public function isLowGrade(?float $grade, ScmRules $rules): bool
    {
        return $grade !== null && round($grade, 2) >= round($rules->get('low_grade_threshold'), 2);
    }

    /** "Lower than 2.25" on the 1.0-best scale = numerically greater; used for both GWA and SMCT. */
    public function isBelowStandard(?float $value, ScmRules $rules): bool
    {
        return $value !== null && $value > $rules->get('standard_gwa');
    }

    /** @param list<string> $ratings values E|VG|NI */
    public function characterTraitSummary(array $ratings): array
    {
        $counts = ['E' => 0, 'VG' => 0, 'NI' => 0];
        foreach ($ratings as $rating) {
            if (isset($counts[$rating])) {
                $counts[$rating]++;
            }
        }

        $mode = null;
        $max = max($counts);
        if ($max > 0) {
            foreach (self::RATING_ORDER as $candidate) { // first max wins, like MATCH(MAX(),…,0)
                if ($counts[$candidate] === $max) {
                    $mode = $candidate;
                    break;
                }
            }
        }

        return $counts + ['mode' => $mode];
    }

    /** @param list<?string> $traitModes the A–G trait modes */
    public function characterOverall(array $traitModes): array
    {
        return $this->characterTraitSummary(array_values(array_filter($traitModes)));
    }

    public function percent(int $part, int $whole): float
    {
        return $whole === 0 ? 0.0 : $part / $whole;
    }
}
