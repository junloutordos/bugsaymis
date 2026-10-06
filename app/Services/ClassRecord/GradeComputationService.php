<?php

namespace App\Services\ClassRecord;

/**
 * Pure grade computation engine for the PSHS-Caraga Class Record module.
 *
 * No database calls — all data is passed in as parameters so this service
 * is fully unit-testable without hitting the database.
 */
class GradeComputationService
{
    // ── Method 1 ─────────────────────────────────────────────────────────────

    /**
     * Compute the aggregate score for one grading category.
     *
     * @param  array<int|float|null> $scores     Raw scores (null = not entered → treated as 0)
     * @param  array<int|float>      $maxScores  Maximum possible scores per assessment
     * @param  float                 $weight     Category weight (e.g. 0.70 for 70%)
     * @return array{total: float, maxTotal: float, percentage: float, weightedPercentage: float}
     */
    public function computeCategoryScore(array $scores, array $maxScores, float $weight): array
    {
        $total    = array_sum(array_map(fn ($s) => $s ?? 0, $scores));
        $maxTotal = array_sum($maxScores);

        $percentage         = $maxTotal > 0 ? $total / $maxTotal : 0.0;
        $weightedPercentage = $percentage * $weight;

        return compact('total', 'maxTotal', 'percentage', 'weightedPercentage');
    }

    // ── Method 4 (declared before Method 2 that calls it) ────────────────────

    /**
     * Look up the grade equivalent for a given percentage score.
     *
     * @param  float $percentageScore  TW% × 100 (0–100)
     * @param  iterable $stanineLookup Collection or array of stanine rows
     *         each row must have: percentage, grade_equivalent, adjectival_equivalent
     * @return array{gradeEquivalent: float, adjectivalEquivalent: string}
     */
    public function lookupGradeEquivalent(float $percentageScore, iterable $stanineLookup): array
    {
        // Convert to integer, clamped to the table range 39–100
        $pct = max(39, min(100, (int) floor($percentageScore)));

        foreach ($stanineLookup as $row) {
            $rowPct = is_array($row) ? (int) $row['percentage'] : (int) $row->percentage;
            if ($rowPct === $pct) {
                return [
                    'gradeEquivalent'     => is_array($row) ? (float) $row['grade_equivalent'] : (float) $row->grade_equivalent,
                    'adjectivalEquivalent'=> is_array($row) ? $row['adjectival_equivalent'] : $row->adjectival_equivalent,
                ];
            }
        }

        // Fallback — should not happen if lookup is complete (39–100)
        return ['gradeEquivalent' => 4.510, 'adjectivalEquivalent' => 'Failed'];
    }

    // ── Method 2 ─────────────────────────────────────────────────────────────

    /**
     * Compute the full quarter grade for one student given their category results.
     *
     * @param  array $categoryResults  [ ['categoryCode' => 'AA', 'percentage' => 0.85, 'weight' => 0.70], ... ]
     * @param  iterable $stanineLookup
     * @return array{
     *   totalWeightedPercentage: float,
     *   percentageScore: float,
     *   gradeEquivalent: float,
     *   adjectivalEquivalent: string
     * }
     */
    public function computeStudentQuarterGrade(array $categoryResults, iterable $stanineLookup, string $scheme = self::SCHEME_LEGACY): array
    {
        $totalWeightedPercentage = array_sum(
            array_map(fn ($r) => ($r['percentage'] ?? 0.0) * ($r['weight'] ?? 0.0), $categoryResults)
        );

        $percentageScore = round($totalWeightedPercentage * 100, 2);

        $lookup = $scheme === self::SCHEME_V2
            ? $this->percentToGradeEquivalent($percentageScore)
            : $this->lookupGradeEquivalent($percentageScore, $stanineLookup);

        return [
            'totalWeightedPercentage' => $totalWeightedPercentage,
            'percentageScore'         => $percentageScore,
            'gradeEquivalent'         => $lookup['gradeEquivalent'],
            'adjectivalEquivalent'    => $lookup['adjectivalEquivalent'],
        ];
    }

    // ── Method 3 ─────────────────────────────────────────────────────────────

    /**
     * Compute the running (cumulative) grade after applying the rolling formula.
     *
     * Q1: finalGrade = truncate2(currentQuarterGE)
     * Q2–Q4: finalGrade = truncate2((currentQGE × 2/3) + (previousRunning × 1/3))
     *
     * Final grades are TRUNCATED (not rounded) to 2 decimal places per STA-9,
     * e.g. 1.811 → 1.81, 1.856 → 1.85. The previous running grade is already
     * truncated, so the roll-forward uses the value the teacher sees on screen.
     *
     * @param  float      $currentQuarterGE
     * @param  float|null $previousRunningGrade  null for Q1
     * @param  int        $quarter               1–4
     * @param  iterable   $stanineLookup
     * @return array{finalGrade: float, finalGradeGE: float, runningAdjectival: string}
     */
    public function computeRunningGrade(
        float $currentQuarterGE,
        ?float $previousRunningGrade,
        int $quarter,
        iterable $stanineLookup,
        string $scheme = self::SCHEME_LEGACY,
    ): array {
        if ($scheme === self::SCHEME_V2) {
            return $this->computeCumulativeGrade($currentQuarterGE, $previousRunningGrade, $quarter);
        }

        if ($quarter === 1) {
            $finalGrade = $this->truncateGrade($currentQuarterGE);
        } elseif ($previousRunningGrade === null) {
            // Q1 was never computed — use 5.0 (Failed) as default previous grade
            $raw        = ($currentQuarterGE * (2 / 3)) + (5.0 * (1 / 3));
            $finalGrade = $this->truncateGrade($raw);
        } else {
            $raw        = ($currentQuarterGE * (2 / 3)) + ($previousRunningGrade * (1 / 3));
            $finalGrade = $this->truncateGrade($raw);
        }

        // Convert the running GE back to a percentage to look up the adjectival
        // We reverse-look-up: find the stanine row where grade_equivalent matches closest.
        // Simpler: derive adjectival by doing a forward lookup from the GE itself.
        $adjectival = $this->lookupAdjectivalByGE($finalGrade, $stanineLookup);

        return [
            'finalGrade'       => $finalGrade,
            'finalGradeGE'     => $finalGrade,        // GE is the final grade for class records
            'runningAdjectival'=> $adjectival,
        ];
    }

    // ── Grading System V2 (CIM 4.6 Rev 2, SY 2026-2027 onward) ───────────────

    public const SCHEME_LEGACY = 'legacy';
    public const SCHEME_V2     = 'v2';

    /** First school year (by start year) graded under CIM 4.6 Rev 2. */
    private const V2_FIRST_SCHOOL_YEAR = 2026;

    /**
     * Which grading scheme a school year uses. $schoolYearName is e.g. "2026-2027".
     */
    public static function schemeForSchoolYear(?string $schoolYearName): string
    {
        if ($schoolYearName !== null && preg_match('/^\s*(\d{4})/', $schoolYearName, $m)
            && (int) $m[1] >= self::V2_FIRST_SCHOOL_YEAR) {
            return self::SCHEME_V2;
        }

        return self::SCHEME_LEGACY;
    }

    /**
     * CIM 4.6 §3.3 — percent → Grade Equivalent (11 steps, 1.00 … 5.00).
     *
     * @return array{gradeEquivalent: float, adjectivalEquivalent: string}
     */
    public function percentToGradeEquivalent(float $percentageScore): array
    {
        $ge = match (true) {
            $percentageScore >= 96 => 1.00,
            $percentageScore >= 90 => 1.25,
            $percentageScore >= 84 => 1.50,
            $percentageScore >= 78 => 1.75,
            $percentageScore >= 72 => 2.00,
            $percentageScore >= 66 => 2.25,
            $percentageScore >= 60 => 2.50,
            $percentageScore >= 55 => 2.75,
            $percentageScore >= 50 => 3.00,
            $percentageScore >= 40 => 4.00,
            default                => 5.00,
        };

        return ['gradeEquivalent' => $ge, 'adjectivalEquivalent' => $this->adjectivalForGradeEquivalent($ge)];
    }

    /** CIM 4.6 §3.3 adjectival groups, keyed by the (transmuted) Grade Equivalent. */
    public function adjectivalForGradeEquivalent(float $ge): string
    {
        return match (true) {
            $ge <= 1.00 => 'Excellent',
            $ge <= 1.50 => 'Very Good',
            $ge <= 2.00 => 'Good',
            $ge <= 2.50 => 'Satisfactory',
            $ge <= 3.00 => 'Fair',
            $ge <= 4.00 => 'Failed on Condition',
            default     => 'Failed',
        };
    }

    /**
     * CIM 4.6 §3.2 — transmute a cumulative average (already truncated to 3dp,
     * passed here in thousandths) to the Quarter Grade.
     */
    public function transmuteAverage(int $averageMilli): float
    {
        return match (true) {
            $averageMilli <= 1125 => 1.00,
            $averageMilli <= 1375 => 1.25,
            $averageMilli <= 1625 => 1.50,
            $averageMilli <= 1875 => 1.75,
            $averageMilli <= 2125 => 2.00,
            $averageMilli <= 2375 => 2.25,
            $averageMilli <= 2625 => 2.50,
            $averageMilli <= 2875 => 2.75,
            $averageMilli <= 3500 => 3.00,
            $averageMilli <= 4500 => 4.00,
            default               => 5.00,
        };
    }

    /**
     * CIM 4.6 §3.1 cumulative grading.
     *
     * Q1: Final Grade = the quarter's Grade Equivalent (no formula).
     * Q2–Q4: average = ⅔ × current GE + ⅓ × previous Final Grade, truncated to
     * 3dp, then transmuted (§3.2) to the Final Grade for the quarter.
     *
     * Done in whole hundredths/thousandths so 1.75 × ⅔ never loses a digit to
     * float error. A missing previous grade counts as 5.00, as in the legacy path.
     *
     * @return array{finalGrade: float, finalGradeGE: float, runningAdjectival: string,
     *               currentWeighted: ?float, previousGrade: ?float, previousWeighted: ?float, average: ?float}
     */
    public function computeCumulativeGrade(float $currentQuarterGE, ?float $previousFinalGrade, int $quarter): array
    {
        if ($quarter === 1) {
            return [
                'finalGrade'        => $currentQuarterGE,
                'finalGradeGE'      => $currentQuarterGE,
                'runningAdjectival' => $this->adjectivalForGradeEquivalent($currentQuarterGE),
                'currentWeighted'   => null,
                'previousGrade'     => null,
                'previousWeighted'  => null,
                'average'           => null,
            ];
        }

        $previous = $previousFinalGrade ?? 5.0;
        $cur100   = (int) round($currentQuarterGE * 100);
        $prev100  = (int) round($previous * 100);

        $averageMilli = intdiv((2 * $cur100 + $prev100) * 10, 3);   // floor = truncate to 3dp
        $finalGrade   = $this->transmuteAverage($averageMilli);

        return [
            'finalGrade'        => $finalGrade,
            'finalGradeGE'      => $finalGrade,
            'runningAdjectival' => $this->adjectivalForGradeEquivalent($finalGrade),
            'currentWeighted'   => round($currentQuarterGE * 2 / 3, 4),
            'previousGrade'     => $previous,
            'previousWeighted'  => round($previous / 3, 4),
            'average'           => $averageMilli / 1000.0,
        ];
    }

    // ── Method 5 ─────────────────────────────────────────────────────────────

    /**
     * Orchestrator: compute all derived values for every student in a quarter.
     *
     * @param  array $data {
     *   quarter: int,
     *   gradingOption: { categories: [{ id, code, weight, assessments: [{ id, maxScore }] }] },
     *   students: [{ id, scores: { [assessmentId]: float|null } }],
     *   stanineLookup: iterable,
     *   previousQuarterGrades: { [studentId]: float|null }
     * }
     * @return array{ students: array }
     */
    public function computeFullClassRecord(array $data): array
    {
        $quarter               = $data['quarter'];
        $categories            = $data['gradingOption']['categories'] ?? [];
        $students              = $data['students'] ?? [];
        $stanineLookup         = $data['stanineLookup'] ?? [];
        $previousQuarterGrades = $data['previousQuarterGrades'] ?? [];
        $scheme                = $data['gradingScheme'] ?? self::SCHEME_LEGACY;

        $results = [];

        foreach ($students as $student) {
            $studentId     = $student['id'];
            $scores        = $student['scores'] ?? [];
            $categoryRows  = [];

            foreach ($categories as $category) {
                $catId       = $category['id'];
                $catCode     = $category['code'];
                $weight      = (float) $category['weight'];
                $assessments = $category['assessments'] ?? [];

                $rawScores  = [];
                $maxScores  = [];
                foreach ($assessments as $assessment) {
                    $aid         = $assessment['id'];
                    $rawScores[] = $scores[$aid] ?? null;
                    $maxScores[] = (float) $assessment['maxScore'];
                }

                $catResult = $this->computeCategoryScore($rawScores, $maxScores, $weight);
                $categoryRows[] = array_merge($catResult, [
                    'categoryId'   => $catId,
                    'categoryCode' => $catCode,
                    'weight'       => $weight,
                ]);
            }

            $quarterGrade = $this->computeStudentQuarterGrade($categoryRows, $stanineLookup, $scheme);

            $prevGrade    = $previousQuarterGrades[$studentId] ?? null;
            $running      = $this->computeRunningGrade(
                $quarterGrade['gradeEquivalent'],
                is_null($prevGrade) ? null : (float) $prevGrade,
                $quarter,
                $stanineLookup,
                $scheme
            );

            $results[] = [
                'studentId'               => $studentId,
                'categories'              => $categoryRows,
                'totalWeightedPercentage' => $quarterGrade['totalWeightedPercentage'],
                'percentageScore'         => $quarterGrade['percentageScore'],
                'gradeEquivalent'         => $quarterGrade['gradeEquivalent'],
                'adjectivalEquivalent'    => $quarterGrade['adjectivalEquivalent'],
                'runningGrade'            => $running['finalGrade'],
                'runningGradeGE'          => $running['finalGradeGE'],
                'runningAdjectival'       => $running['runningAdjectival'],
                // V2 breakdown columns (null under the legacy scheme / Q1)
                'currentWeighted'         => $running['currentWeighted'] ?? null,
                'previousGrade'           => $running['previousGrade'] ?? null,
                'previousWeighted'        => $running['previousWeighted'] ?? null,
                'average'                 => $running['average'] ?? null,
            ];
        }

        return ['students' => $results, 'gradingScheme' => $scheme];
    }

    // ── Method 6 ─────────────────────────────────────────────────────────────

    /**
     * Compute the final annual grade from 4 quarterly GEs.
     *
     * Formula: simple average of all 4 quarterly GEs, truncated to 2 decimal places (STA-9).
     * Confirm this formula with the CID Chief / Registrar before shipping.
     *
     * @param  float $q1GE  Quarter 1 grade equivalent
     * @param  float $q2GE  Quarter 2 grade equivalent
     * @param  float $q3GE  Quarter 3 grade equivalent
     * @param  float $q4GE  Quarter 4 grade equivalent
     * @param  iterable $stanineLookup
     * @return array{ finalGE: float, adjectivalEquivalent: string }
     */
    public function computeFinalGrade(
        float $q1GE,
        float $q2GE,
        float $q3GE,
        float $q4GE,
        iterable $stanineLookup,
        string $scheme = self::SCHEME_LEGACY,
    ): array {
        if ($scheme === self::SCHEME_V2) {
            // The system is cumulative: the Q4 Final Grade already is ⅔ Q4 + ⅓ Q3 Final Grade,
            // and is the annual Final Grade. Callers pass the four quarters' Final Grades.
            return [
                'finalGE'              => $q4GE,
                'adjectivalEquivalent' => $this->adjectivalForGradeEquivalent($q4GE),
            ];
        }

        $finalGE    = $this->truncateGrade(($q1GE + $q2GE + $q3GE + $q4GE) / 4);
        $adjectival = $this->lookupAdjectivalByGE($finalGE, $stanineLookup);

        return [
            'finalGE'              => $finalGE,
            'adjectivalEquivalent' => $adjectival,
        ];
    }

    // ── Private helpers ───────────────────────────────────────────────────────

    /**
     * Truncate (never round) a final grade to 2 decimal places per STA-9:
     * 1.811 → 1.81, 1.856 → 1.85.
     *
     * The epsilon guards float representation error — floor(1.15 * 100) is 114,
     * which would wrongly truncate 1.15 to 1.14. Mirrored by truncateGrade()
     * in resources/js/Utils/ClassRecord/gradeUtils.js.
     */
    public function truncateGrade(float $value): float
    {
        return floor($value * 100 + 1e-9) / 100;
    }

    /**
     * Given a GE value, find the matching adjectival by reverse-scanning the lookup table.
     * Returns the adjectival of the nearest matching row (exact match on grade_equivalent).
     */
    private function lookupAdjectivalByGE(float $ge, iterable $stanineLookup): string
    {
        // Final grades are truncated to 2dp, so compare against each row's GE truncated the same way.
        $ge = $this->truncateGrade($ge);
        foreach ($stanineLookup as $row) {
            $rowGe = $this->truncateGrade(is_array($row) ? (float) $row['grade_equivalent'] : (float) $row->grade_equivalent);
            if ($rowGe === $ge) {
                return is_array($row) ? $row['adjectival_equivalent'] : $row->adjectival_equivalent;
            }
        }
        // If no exact match, return based on known ranges
        if ($ge <= 1.140) return 'Excellent';
        if ($ge <= 1.600) return 'Very Good';
        if ($ge <= 2.100) return 'Good';
        if ($ge <= 2.600) return 'Satisfactory';
        if ($ge <= 3.379) return 'Fair';
        if ($ge <= 4.402) return 'Failed on Condition';
        return 'Failed';
    }

    // ── Compliance-mode methods ─────────────────────────────────────────────
    //
    // For subjects graded by compliance (e.g. Values Education) rather than
    // numeric score — a "score" is really a checkbox (1 = complied,
    // 0 = did not), and the output is a completion percentage + a
    // qualitative remark instead of a percentage/GE/adjectival. The category
    // weighting math is identical to the numeric path (computeCategoryScore
    // is reused as-is); only what happens AFTER the weighted sum differs.

    /**
     * Compute one student's quarter-level compliance result: the same
     * weighted-sum math as computeStudentQuarterGrade(), but the output is a
     * compliance percentage + a pass/fail remark (using the option's own
     * configurable threshold and label text) instead of a GE/adjectival.
     *
     * @param  array  $categoryResults  [ ['percentage' => 0.85, 'weight' => 0.70], ... ] — same shape as the numeric path
     * @param  float  $passThreshold    0–1, e.g. 0.75 for "75% of activities completed"
     * @param  string $passLabel        e.g. "Completed"
     * @param  string $failLabel        e.g. "Not Completed"
     * @return array{compliancePercentage: float, remark: string, passed: bool}
     */
    public function computeComplianceCategory(array $categoryResults, float $passThreshold, string $passLabel, string $failLabel): array
    {
        $totalWeightedPercentage = array_sum(
            array_map(fn ($r) => ($r['percentage'] ?? 0.0) * ($r['weight'] ?? 0.0), $categoryResults)
        );

        $compliancePercentage = round($totalWeightedPercentage * 100, 2);
        $passed = $totalWeightedPercentage >= $passThreshold;

        return [
            'compliancePercentage' => $compliancePercentage,
            'remark'               => $passed ? $passLabel : $failLabel,
            'passed'               => $passed,
        ];
    }

    /**
     * Orchestrator for compliance mode: same per-student/per-category
     * weighted-sum pipeline as computeFullClassRecord(), but ending in a
     * compliance percentage + remark for every student instead of a
     * percentage/GE/adjectival. "Assessments" here are compliance checkboxes
     * — a score of 1 = complied, 0/null = did not (same convention already
     * used by the ILA compliance-to-score conversion elsewhere in this
     * module), so computeCategoryScore's existing null-as-zero handling
     * applies unchanged.
     *
     * @param  array $data {
     *   gradingOption: { categories: [{ id, code, weight, assessments: [{ id, maxScore }] }] },
     *   students: [{ id, scores: { [assessmentId]: float|null } }],
     *   passThreshold: float, passLabel: string, failLabel: string,
     * }
     * @return array{ students: array }
     */
    public function computeFullComplianceClassRecord(array $data): array
    {
        $categories    = $data['gradingOption']['categories'] ?? [];
        $students      = $data['students'] ?? [];
        $passThreshold = (float) ($data['passThreshold'] ?? 0.75);
        $passLabel     = $data['passLabel'] ?? 'Completed';
        $failLabel     = $data['failLabel'] ?? 'Not Completed';

        $results = [];

        foreach ($students as $student) {
            $studentId    = $student['id'];
            $scores       = $student['scores'] ?? [];
            $categoryRows = [];

            foreach ($categories as $category) {
                $catId       = $category['id'];
                $catCode     = $category['code'];
                $weight      = (float) $category['weight'];
                $assessments = $category['assessments'] ?? [];

                $rawScores = [];
                $maxScores = [];
                foreach ($assessments as $assessment) {
                    $aid         = $assessment['id'];
                    $rawScores[] = $scores[$aid] ?? null;
                    $maxScores[] = (float) $assessment['maxScore'];
                }

                $catResult = $this->computeCategoryScore($rawScores, $maxScores, $weight);
                $categoryRows[] = array_merge($catResult, [
                    'categoryId'   => $catId,
                    'categoryCode' => $catCode,
                    'weight'       => $weight,
                ]);
            }

            $compliance = $this->computeComplianceCategory($categoryRows, $passThreshold, $passLabel, $failLabel);

            $results[] = [
                'studentId'             => $studentId,
                'categories'            => $categoryRows,
                'compliancePercentage'  => $compliance['compliancePercentage'],
                'remark'                => $compliance['remark'],
                'passed'                => $compliance['passed'],
            ];
        }

        return ['students' => $results];
    }

    /**
     * Combine four quarters' compliance percentages into a school-year-end
     * remark, per the grading option's configured rule:
     *   - 'all_quarters_pass': every quarter individually met the pass
     *     threshold — one failing quarter fails the whole school year.
     *   - 'average_threshold': the average of the 4 quarters' percentages is
     *     compared against the same pass threshold.
     * A null entry (quarter never graded/no data) counts as not passed —
     * an incomplete school year cannot silently read as "Completed".
     *
     * @param  array<float|null> $quarterPercentages  four 0–100 values, one per quarter (null = ungraded)
     * @param  string            $rule                'all_quarters_pass' | 'average_threshold'
     * @param  float             $passThreshold        0–1
     */
    public function computeComplianceSchoolYearRemark(
        array $quarterPercentages,
        string $rule,
        float $passThreshold,
        string $passLabel,
        string $failLabel,
    ): array {
        $thresholdPct = $passThreshold * 100;

        if ($rule === 'average_threshold') {
            $present = array_filter($quarterPercentages, fn ($v) => $v !== null);
            $average = count($present) > 0 ? array_sum($present) / count($present) : 0.0;
            $passed  = count($present) === count($quarterPercentages) && $average >= $thresholdPct;

            return [
                'averagePercentage' => round($average, 2),
                'remark'            => $passed ? $passLabel : $failLabel,
                'passed'            => $passed,
            ];
        }

        // 'all_quarters_pass' (default): every quarter must individually meet the threshold.
        $passed = count($quarterPercentages) > 0
            && array_reduce(
                $quarterPercentages,
                fn ($carry, $pct) => $carry && $pct !== null && $pct >= $thresholdPct,
                true,
            );

        $present = array_filter($quarterPercentages, fn ($v) => $v !== null);
        $average = count($present) > 0 ? array_sum($present) / count($present) : 0.0;

        return [
            'averagePercentage' => round($average, 2),
            'remark'            => $passed ? $passLabel : $failLabel,
            'passed'            => $passed,
        ];
    }
}
