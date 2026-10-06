<?php

namespace Tests\Unit;

use App\Services\ClassRecord\GradeComputationService;
use PHPUnit\Framework\TestCase;

/**
 * CIM 4.6 Grading System V2 Rev 2 (effective SY 2026-2027): §3.3 percent→GE,
 * §3.1 cumulative ⅔/⅓ formula, §3.2 transmutation of the 3dp-truncated average.
 * Mirrored by tests/js/gradeUtils.test.mjs.
 */
class GradeComputationServiceV2Test extends TestCase
{
    private GradeComputationService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new GradeComputationService;
    }

    public function test_scheme_is_v2_from_sy_2026_2027_onward(): void
    {
        $this->assertSame('legacy', GradeComputationService::schemeForSchoolYear('2025-2026'));
        $this->assertSame('v2', GradeComputationService::schemeForSchoolYear('2026-2027'));
        $this->assertSame('v2', GradeComputationService::schemeForSchoolYear('2027-2028'));
        $this->assertSame('legacy', GradeComputationService::schemeForSchoolYear(null));
        $this->assertSame('legacy', GradeComputationService::schemeForSchoolYear('garbage'));
    }

    /** @dataProvider percentProvider */
    public function test_percent_to_grade_equivalent_follows_section_3_3(float $pct, float $ge, string $adj): void
    {
        $r = $this->service->percentToGradeEquivalent($pct);
        $this->assertSame($ge, $r['gradeEquivalent']);
        $this->assertSame($adj, $r['adjectivalEquivalent']);
    }

    public static function percentProvider(): array
    {
        return [
            [100, 1.00, 'Excellent'], [96, 1.00, 'Excellent'],
            [95.99, 1.25, 'Very Good'], [90, 1.25, 'Very Good'],
            [89.99, 1.50, 'Very Good'], [84, 1.50, 'Very Good'],
            [83.99, 1.75, 'Good'], [78, 1.75, 'Good'],
            [77.99, 2.00, 'Good'], [72, 2.00, 'Good'],
            [71.99, 2.25, 'Satisfactory'], [66, 2.25, 'Satisfactory'],
            [65.99, 2.50, 'Satisfactory'], [60, 2.50, 'Satisfactory'],
            [59.99, 2.75, 'Fair'], [55, 2.75, 'Fair'],
            [54.99, 3.00, 'Fair'], [50, 3.00, 'Fair'],
            [49.99, 4.00, 'Failed on Condition'], [40, 4.00, 'Failed on Condition'],
            [39.99, 5.00, 'Failed'], [0, 5.00, 'Failed'],
        ];
    }

    /** @dataProvider transmuteProvider */
    public function test_transmute_average_follows_section_3_2(int $milli, float $grade): void
    {
        $this->assertSame($grade, $this->service->transmuteAverage($milli));
    }

    public static function transmuteProvider(): array
    {
        return [
            [1000, 1.00], [1125, 1.00], [1126, 1.25], [1375, 1.25], [1376, 1.50], [1625, 1.50],
            [1626, 1.75], [1875, 1.75], [1876, 2.00], [2125, 2.00], [2126, 2.25], [2375, 2.25],
            [2376, 2.50], [2625, 2.50], [2626, 2.75], [2875, 2.75], [2876, 3.00], [3500, 3.00],
            [3501, 4.00], [4500, 4.00], [4501, 5.00], [5000, 5.00],
        ];
    }

    public function test_q1_final_grade_is_just_the_grade_equivalent(): void
    {
        $r = $this->service->computeCumulativeGrade(1.50, null, 1);
        $this->assertSame(1.50, $r['finalGrade']);
        $this->assertNull($r['average']);
        $this->assertSame('Very Good', $r['runningAdjectival']);
    }

    /** The worked example agreed with the user: Q1 1.50, Q2 1.75 → average 1.666 → Final 1.75. */
    public function test_q2_blends_one_third_q1_and_two_thirds_q2_then_transmutes(): void
    {
        $r = $this->service->computeCumulativeGrade(1.75, 1.50, 2);
        $this->assertSame(1.666, $r['average']);        // truncated, not rounded to 1.667
        $this->assertSame(1.75, $r['finalGrade']);
        $this->assertSame(1.1667, $r['currentWeighted']);
        $this->assertSame(0.5, $r['previousWeighted']);
        $this->assertSame(1.50, $r['previousGrade']);
    }

    public function test_q3_uses_the_transmuted_q2_final_grade_not_the_raw_average(): void
    {
        // Q2 Final = 1.75 (average was 1.666). Q3 GE 1.25 → 1.75/3 + 1.25×2/3 = 1.416 → 1.50
        $r = $this->service->computeCumulativeGrade(1.25, 1.75, 3);
        $this->assertSame(1.416, $r['average']);
        $this->assertSame(1.50, $r['finalGrade']);
    }

    public function test_exact_thirds_do_not_lose_a_thousandth_to_float_error(): void
    {
        // 2/3 × 1.50 + 1/3 × 1.50 = exactly 1.500
        $this->assertSame(1.5, $this->service->computeCumulativeGrade(1.50, 1.50, 2)['average']);
        // 2/3 × 3.00 + 1/3 × 3.00 = exactly 3.000
        $this->assertSame(3.0, $this->service->computeCumulativeGrade(3.00, 3.00, 4)['average']);
    }

    public function test_missing_previous_grade_counts_as_failed(): void
    {
        // (1.00 × 2 + 5.00) / 3 = 2.333 → 2.25
        $r = $this->service->computeCumulativeGrade(1.00, null, 2);
        $this->assertSame(2.333, $r['average']);
        $this->assertSame(2.25, $r['finalGrade']);
    }

    public function test_annual_final_grade_is_the_q4_final_grade(): void
    {
        $r = $this->service->computeFinalGrade(1.25, 1.50, 1.75, 2.00, [], GradeComputationService::SCHEME_V2);
        $this->assertSame(2.00, $r['finalGE']);
        $this->assertSame('Good', $r['adjectivalEquivalent']);
    }

    public function test_full_class_record_v2_chain_q1_to_q4(): void
    {
        $category = fn (int $aid) => [['id' => 1, 'code' => 'ALL', 'weight' => 1.0, 'assessments' => [['id' => $aid, 'maxScore' => 100]]]];
        $run = function (int $q, float $score, ?float $prev) use ($category) {
            $row = $this->service->computeFullClassRecord([
                'quarter' => $q,
                'gradingScheme' => 'v2',
                'gradingOption' => ['categories' => $category(1)],
                'students' => [['id' => 7, 'scores' => [1 => $score]]],
                'stanineLookup' => [],
                'previousQuarterGrades' => $prev === null ? [] : [7 => $prev],
            ])['students'][0];

            return $row;
        };

        $q1 = $run(1, 86, null);                    // 86% → GE 1.50
        $this->assertSame(1.50, $q1['gradeEquivalent']);
        $this->assertSame(1.50, $q1['runningGrade']);

        $q2 = $run(2, 78, $q1['runningGrade']);     // 78% → GE 1.75; avg 1.666 → 1.75
        $this->assertSame(1.75, $q2['gradeEquivalent']);
        $this->assertSame(1.666, $q2['average']);
        $this->assertSame(1.75, $q2['runningGrade']);

        $q3 = $run(3, 90, $q2['runningGrade']);     // 90% → GE 1.25; avg 1.416 → 1.50
        $this->assertSame(1.416, $q3['average']);
        $this->assertSame(1.50, $q3['runningGrade']);

        $q4 = $run(4, 96, $q3['runningGrade']);     // 96% → GE 1.00; avg 1.166 → 1.25
        $this->assertSame(1.166, $q4['average']);
        $this->assertSame(1.25, $q4['runningGrade']);
    }

    public function test_legacy_scheme_is_unchanged(): void
    {
        $legacy = $this->service->computeRunningGrade(1.52, 1.98, 2, []);
        $this->assertSame(1.67, $legacy['finalGrade']);   // truncate2((1.52×⅔)+(1.98×⅓)) = 1.673
    }
}
