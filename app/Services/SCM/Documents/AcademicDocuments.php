<?php

namespace App\Services\SCM\Documents;

use App\Models\FacultyLoading\Subject;
use App\Services\SCM\ScmComputeService;
use App\Services\SCM\ScmRules;

class AcademicDocuments
{
    public function __construct(private ScmComputeService $c)
    {
    }

    public function gradingSheet(array $data): array
    {
        $columns = array_column($data['subjects'], 'label');
        $rows = ['M' => [], 'F' => []];
        foreach ($data['students'] as $s) {
            $cells = [];
            foreach ($columns as $label) {
                $g = $s['grades'][$label] ?? ['grade' => null, 'compliance' => false, 'subject' => null];
                $cells[$label] = ['grade' => $g['grade'], 'compliance' => (bool) $g['compliance'], 'subject' => $g['subject'] ?? null];
            }
            $rows[$s['sex']][] = [
                'no' => count($rows[$s['sex']]) + 1, 'id' => $s['id'], 'name' => $s['name'], 'cells' => $cells,
                'smct' => $s['smct'], 'gwa' => $s['gwa'], 'trunc' => $s['gwa_display'],
            ];
        }

        $names = [];
        foreach ($rows as $sexRows) {
            foreach ($sexRows as $r) {
                foreach ($r['cells'] as $c) {
                    if (stripos((string) $c['subject'], 'Elective:') === 0) {
                        $names[$c['subject']] = true;
                    }
                }
            }
        }
        $codes = $names ? Subject::whereIn('name', array_keys($names))->orderBy('school_year_id')->pluck('code', 'name')->all() : [];

        return [
            'columns' => $columns,
            'subject_codes' => $codes,
            'units' => array_column($data['subjects'], 'weight', 'label'),
            'smct_labels' => array_values(array_column(array_filter($data['subjects'], fn ($x) => $x['in_smct']), 'label')),
            'males' => $rows['M'], 'females' => $rows['F'],
        ];
    }

    public function directorsList(array $data, ScmRules $rules): array
    {
        $qualified = array_values(array_filter(
            $data['students'],
            fn ($s) => $this->c->qualifiesDirectorsList($s['gwa'], $s['unexcused_points'], $rules),
        ));
        usort($qualified, fn ($a, $b) => [$a['last'], $a['first']] <=> [$b['last'], $b['first']]);

        $rows = ['M' => [], 'F' => []];
        foreach ($qualified as $s) {
            $rows[$s['sex']][] = [
                'no' => count($rows[$s['sex']]) + 1, 'name' => $s['name'],
                'scholar' => match ($s['scholar']) { 'City' => 'City Scholar', 'Regional' => 'Regional Scholar', default => '' },
                'average' => $s['gwa_display'],
            ];
        }
        $m = count($rows['M']);
        $f = count($rows['F']);

        return ['males' => $rows['M'], 'females' => $rows['F'], 'count' => ['male' => $m, 'female' => $f], 'footer' => "(Male - {$m} , Female - {$f})"];
    }

    public function lowGradeSummary(array $data, ScmRules $rules): array
    {
        $units = array_column($data['subjects'], 'weight', 'label');
        $rows = [];
        $seen = ['M' => [], 'F' => []];
        foreach ($data['students'] as $s) {
            $lows = $this->lowGrades($s, $rules);
            if ($lows === []) {
                continue;
            }
            $total = (float) array_sum(array_map(fn ($label) => $units[$label] ?? 0, array_keys($lows)));
            foreach ($lows as $label => $g) {
                $rows[] = [
                    'name' => $s['name'], 'sex' => $s['sex'], 'subject' => $g['subject'] ?? $label,
                    'units' => (float) ($units[$label] ?? 0), 'grade' => $g['grade'],
                    'smct' => $s['smct'], 'gwa' => $s['gwa'], 'total_units' => $total,
                ];
            }
            $seen[$s['sex']][$s['id']] = true;
        }
        $m = count($seen['M']);
        $f = count($seen['F']);

        return ['rows' => $rows, 'count' => ['male' => $m, 'female' => $f], 'none' => $rows === [], 'footer' => "(MALE - {$m} , FEMALE - {$f} )"];
    }

    public function smctGwaSummary(array $data, ScmRules $rules, array $narratives): array
    {
        $units = array_column($data['subjects'], 'weight', 'label');
        $rows = [];
        $count = ['M' => 0, 'F' => 0];
        foreach ($data['students'] as $s) {
            if (! ($this->c->isBelowStandard($s['smct'], $rules) || $this->c->isBelowStandard($s['gwa'], $rules))) {
                continue;
            }
            $n = $narratives["{$s['id']}|smct_gwa|"] ?? [];
            $rows[] = [
                'student_id' => $s['id'], 'name' => $s['name'], 'sex' => $s['sex'],
                'subjects' => array_values(array_map(
                    fn ($label, $g) => ['subject' => $g['subject'] ?? $label, 'units' => (float) ($units[$label] ?? 0), 'grade' => $g['grade']],
                    array_keys($this->lowGrades($s, $rules)), $this->lowGrades($s, $rules),
                )),
                'smct' => $s['smct'], 'gwa' => $s['gwa'],
                'problem' => $n['problem'] ?? '', 'actions_adviser' => $n['actions_adviser'] ?? '', 'actions_teacher' => $n['actions_teacher'] ?? '',
                'needs_narrative' => trim((string) ($n['problem'] ?? '')) === '',
            ];
            $count[$s['sex']]++;
        }

        return ['rows' => $rows, 'none' => $rows === [], 'footer' => "(MALE - {$count['M']} , FEMALE - {$count['F']} )"];
    }

    public function lowGradeReport(array $data, ScmRules $rules, array $narratives): array
    {
        $entries = [];
        foreach ($data['students'] as $s) {
            foreach ($this->lowGrades($s, $rules) as $label => $g) {
                $n = $narratives["{$s['id']}|low_grade|{$label}"] ?? [];
                $detail = $s['low_details'][$label] ?? ['previous' => null, 'breakdown' => []];
                $field = fn (string $k) => (string) ($n[$k] ?? '');
                $entries[] = [
                    'student_id' => $s['id'], 'subject_key' => $label, 'name' => $s['name'], 'sex' => $s['sex'], 'dormer' => (bool) ($s['dormer'] ?? false),
                    'subject' => $g['subject'] ?? $label,
                    'present_grade' => $g['grade'], 'previous_grade' => $detail['previous'], 'breakdown' => $detail['breakdown'],
                    'teachers' => $detail['teachers'] ?? [],
                    'observable' => [
                        'academic' => $field('observable_academic'), 'behavioral' => $field('observable_behavioral'), 'attendance' => $field('observable_attendance'),
                    ],
                    'reasons' => $field('reasons'),
                    'actions' => [
                        'student' => $field('actions_student'), 'teacher' => $field('actions_teacher'), 'adviser' => $field('actions_adviser'),
                        'life_coach' => $field('actions_life_coach'), 'dorm_manager' => $field('actions_dorm_manager'),
                    ],
                    'needs_narrative' => trim($field('reasons').$field('actions_adviser').$field('actions_teacher')) === '',
                ];
            }
        }

        return ['entries' => $entries, 'none' => $entries === []];
    }

    /**
     * PSHS-00-F-CID-12 Academic Performance Form: one entry per student and subject at the low-grade threshold. The grade
     * lines come from the class record; interventions are the dated rows the adviser keeps; the anecdotal text is
     * assembled from the Low Grade Report narrative so it is written once.
     *
     * @param  array<string, list<array{date:?string,intervention:string,remarks:string}>>  $interventions  "student|subject" => rows
     * @param  array{name:string,title:string}|null  $fallbackHead  signs instead when the subject teacher heads their own unit (the Assistant CID Chief for Academic Affairs)
     */
    public function academicPerformanceForms(array $data, ScmRules $rules, array $narratives, array $interventions, ?array $fallbackHead = null): array
    {
        $forms = [];
        foreach ($data['students'] as $s) {
            foreach ($this->lowGrades($s, $rules) as $label => $g) {
                $d = $s['low_details'][$label] ?? [];
                $n = $narratives["{$s['id']}|low_grade|{$label}"] ?? [];
                $observations = array_filter([
                    $this->tagged('Academic', $n['observable_academic'] ?? ''),
                    $this->tagged('Behavioral', $n['observable_behavioral'] ?? ''),
                    $this->tagged('Attendance', $n['observable_attendance'] ?? ''),
                    $this->tagged('Reasons given by the student', $n['reasons'] ?? ''),
                ]);
                $selfHead = (bool) ($d['teacher_is_unit_head'] ?? false);
                $components = array_map(fn ($b) => [
                    'label' => $b['label'], 'raw' => $b['score'], 'percent' => round($b['weighted'] * 100, 2),
                ], $d['breakdown'] ?? []);

                $forms[] = [
                    'student_id' => $s['id'], 'subject_key' => $label, 'name' => $s['name'], 'subject' => $g['subject'] ?? $label,
                    'components' => $components,
                    'total' => $components === [] ? null : round(array_sum(array_column($components, 'percent')), 2),
                    'tentative' => $d['tentative'] ?? null,
                    'previous' => $d['previous'] ?? null,
                    'final' => $d['final'] ?? $g['grade'],
                    'teacher' => $d['teacher'] ?? null,
                    'unit_head' => $selfHead ? ($fallbackHead['name'] ?? null) : ($d['unit_head'] ?? null),
                    'unit_head_role' => $selfHead && $fallbackHead ? $fallbackHead['title'] : 'Academic Unit Head',
                    'interventions' => $interventions["{$s['id']}|{$label}"] ?? [],
                    'anecdotal' => implode("\n", $observations),
                ];
            }
        }

        return ['forms' => $forms, 'none' => $forms === []];
    }

    private function tagged(string $tag, string $text): string
    {
        $text = trim($text);

        return $text === '' ? '' : "{$tag}: {$text}";
    }

    /** @return array<string,array> label => grade entry, for numeric (non-compliance) subjects at or worse than the low-grade threshold (2.75) */
    private function lowGrades(array $student, ScmRules $rules): array
    {
        return array_filter(
            $student['grades'],
            fn ($g) => ! $g['compliance'] && $this->c->isLowGrade($g['grade'], $rules),
        );
    }
}
