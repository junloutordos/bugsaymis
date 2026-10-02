<?php

namespace Tests\Unit\SCM;

/**
 * Hand-built collector output (no DB) used by the document-builder unit tests.
 * s1 M City     MATH 1.25 / ENGLISH 1.25 → SMCT 1.25, GWA 1.25; one unexcused tardy in July (0.2 pts)
 * s2 M Regional MATH 2.0  / ENGLISH 2.5  → SMCT 2.0,  GWA 2.25; perfect attendance
 * s3 F City     MATH 3.0  / ENGLISH 2.0  → SMCT 3.0,  GWA 2.5;  Aug: 1 excused cutting + 8 unexcused absences (8 pts → Probationary); low grade in MATH
 * s4 F Regional MATH missing / ENGLISH 1.0 → SMCT null, GWA null; perfect attendance
 */
trait BuildsScmData
{
    protected function blankMonth(array $override = []): array
    {
        return array_merge(['ET' => 0, 'UT' => 0, 'ECC' => 0, 'UCC' => 0, 'EA' => 0, 'UA' => 0, 'inc_uniform' => 0, 'points' => 0.0], $override);
    }

    protected function scmData(): array
    {
        $g = fn (?float $grade, string $subject) => ['grade' => $grade, 'subject' => $subject, 'compliance' => false, 'class_record_id' => 1];
        $student = fn (int $id, string $last, string $first, string $sex, ?string $scholar, array $grades, ?float $smct, ?float $gwa, array $months, float $points, bool $perfect, string $standing) => [
            'id' => $id, 'name' => "{$last}, {$first} X.", 'last' => $last, 'first' => $first, 'mi' => 'X', 'sex' => $sex,
            'scholar' => $scholar, 'dormer' => $scholar === 'Regional', 'grades' => $grades, 'smct' => $smct, 'gwa' => $gwa,
            'gwa_display' => $gwa === null ? null : floor($gwa * 100) / 100, 'months' => $months, 'ytd_months' => array_map(fn ($m) => $m['points'], $months),
            'unexcused_points' => $points, 'perfect' => $perfect, 'standing' => $standing,
            'cases' => [], 'context' => ['discipline' => 0, 'clinic' => 0], 'guidance' => [], 'low_details' => [],
        ];

        return [
            'meta' => [
                'section_id' => 1, 'section' => 'Opal', 'level' => 7, 'school_year' => '2026-2027', 'quarter' => 1,
                'quarter_label' => 'First Quarter', 'quarter_start' => '2026-07-01', 'quarter_end' => '2026-09-30',
                'months' => [['key' => '2026-07', 'label' => 'JULY'], ['key' => '2026-08', 'label' => 'AUGUST'], ['key' => '2026-09', 'label' => 'SEPTEMBER']],
                'ytd_months' => [['key' => '2026-07', 'label' => 'JULY'], ['key' => '2026-08', 'label' => 'AUGUST'], ['key' => '2026-09', 'label' => 'SEPTEMBER']],
                'adviser' => 'DOE, JANE',
            ],
            'rules' => [],
            'subjects' => [
                ['label' => 'MATH 1', 'weight' => 1.0, 'in_smct' => true],
                ['label' => 'ENGLISH 1', 'weight' => 1.0, 'in_smct' => false],
            ],
            'students' => [
                $student(1, 'ALPHA', 'Al', 'M', 'City', ['MATH 1' => $g(1.25, 'Math 1'), 'ENGLISH 1' => $g(1.25, 'English 1')], 1.25, 1.25,
                    ['2026-07' => $this->blankMonth(['UT' => 1, 'points' => 0.2])], 0.2, false, 'Good Standing'),
                $student(2, 'BRAVO', 'Bo', 'M', 'Regional', ['MATH 1' => $g(2.0, 'Math 1'), 'ENGLISH 1' => $g(2.5, 'English 1')], 2.0, 2.25,
                    [], 0.0, true, 'Good Standing'),
                $student(3, 'CHARLIE', 'Cy', 'F', 'City', ['MATH 1' => $g(3.0, 'Math 1'), 'ENGLISH 1' => $g(2.0, 'English 1')], 3.0, 2.5,
                    ['2026-08' => $this->blankMonth(['ECC' => 1, 'UA' => 8, 'points' => 8.0])], 8.0, false, 'Probationary'),
                $student(4, 'DELTA', 'Di', 'F', 'Regional', ['ENGLISH 1' => $g(1.0, 'English 1')], null, null,
                    [], 0.0, true, 'Good Standing'),
            ],
            'reasons' => ['tardies' => ['overslept' => 2, 'traffic' => 1], 'absences' => [], 'cutting' => []],
        ];
    }
}
