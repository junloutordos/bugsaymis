<?php

namespace App\Services\SCM\Documents;

use App\Services\SCM\ScmComputeService;
use App\Services\SCM\ScmRules;

class BehaviorDocuments
{
    public const TRAITS = [
        ['code' => 'A', 'name' => 'Integrity'],
        ['code' => 'B', 'name' => 'Industry and Resourcefulness'],
        ['code' => 'C', 'name' => 'School Rules and Regulations'],
        ['code' => 'D', 'name' => 'Cooperation'],
        ['code' => 'E', 'name' => 'Responsibility'],
        ['code' => 'F', 'name' => 'Respect for Others and Property'],
        ['code' => 'G', 'name' => 'Physical Well-being, Health Consciousness and Grooming'],
    ];

    private const CASE_RANK = ['filed' => 0, 'received' => 1, 'under_review' => 2, 'resolved' => 3];

    public function __construct(private ScmComputeService $c)
    {
    }

    public function anecdotalReport(array $data, ScmRules $rules, array $narratives): array
    {
        $rows = [];
        foreach ($data['students'] as $s) {
            if (! ($this->c->isBelowStandard($s['smct'], $rules) || $this->c->isBelowStandard($s['gwa'], $rules))) {
                continue;
            }
            $n = $narratives["{$s['id']}|anecdotal|"] ?? [];
            $rows[] = [
                'student_id' => $s['id'], 'name' => $s['name'], 'sex' => $s['sex'], 'smct' => $s['smct'], 'gwa' => $s['gwa'],
                'narrative' => (string) ($n['narrative'] ?? ''), 'status' => (string) ($n['status'] ?? ''),
                'needs_narrative' => trim((string) ($n['narrative'] ?? '')) === '',
            ];
        }

        return ['rows' => $rows, 'none' => $rows === []];
    }

    public function academicBehaviorSummary(array $data): array
    {
        $rows = [];
        $count = ['M' => 0, 'F' => 0];
        foreach ($data['students'] as $s) {
            $cases = $s['cases'];
            if ($cases === []) {
                continue;
            }
            $unresolved = $cases;
            usort($unresolved, fn ($a, $b) => (self::CASE_RANK[$a['status']] ?? 9) <=> (self::CASE_RANK[$b['status']] ?? 9));
            $actions = array_values(array_unique(array_filter(array_map(
                fn ($c) => trim((string) ($c['sanction'] ?: $c['interventions'])),
                $cases,
            ))));

            $rows[] = [
                'name' => $s['name'], 'sex' => $s['sex'],
                'nature' => implode('; ', array_values(array_unique(array_column($cases, 'offense')))),
                'frequency' => count($cases),
                'actions' => implode('; ', $actions),
                'status' => ucfirst(str_replace('_', ' ', $unresolved[0]['status'])),
            ];
            $count[$s['sex']]++;
        }

        return [
            'rows' => $rows,
            'footer' => "(MALE - {$count['M']} , FEMALE - {$count['F']} )",
            'note' => '**Please refer to the SDO for this part',
        ];
    }

    /**
     * Consolidates the character rating per student and trait.
     *
     * A trait that has ratings from subject teachers (class-record Character Rating, SWR-2026-0006)
     * uses ONLY those — the mode is taken over every complete rater, the grid prints the first 7 and
     * `extra` counts the rest. A trait without teacher ratings falls back to the adviser's manual
     * cells (the legacy 7-slot grid). A teacher-sourced trait is complete at `$minRaters` raters;
     * a manual trait needs all 7 cells, as before.
     *
     * @param  array<int,array<string,list<?string>>>  $ratings  manual cells: student => trait => 7 cells
     * @param  array{ratings?:array<int,array<string,list<string>>>,by?:array<int,array<string,list<string>>>}  $teacher
     */
    public function characterRating(array $data, array $ratings, array $teacher = [], int $minRaters = 5): array
    {
        $rows = ['M' => [], 'F' => []];
        foreach ($data['students'] as $s) {
            $byTrait = [];
            $modes = [];
            $complete = true;
            $sourced = false;
            $cellAdjustments = [];
            $traitAdjustments = [];
            foreach (self::TRAITS as $t) {
                $code = $t['code'];
                $fromTeachers = array_values($teacher['ratings'][$s['id']][$code] ?? []);
                if ($fromTeachers !== []) {
                    $sourced = true;
                    $cells = array_pad(array_slice($fromTeachers, 0, 7), 7, null);
                    $summary = $this->c->characterTraitSummary($fromTeachers);
                    $traitCells = $teacher['cells'][$s['id']][$code] ?? [];
                    $byTrait[$code] = ['ratings' => $cells, 'source' => 'teachers', 'raters' => count($fromTeachers),
                        'extra' => max(0, count($fromTeachers) - 7), 'by' => array_slice($teacher['by'][$s['id']][$code] ?? [], 0, 7),
                        'cells' => array_slice($traitCells, 0, 7)] + $summary;
                    // The adviser's cell overrides (teacher's own value kept for the footnote and the Adjustments list).
                    foreach ($traitCells as $i => $cell) {
                        if (! empty($cell['override'])) {
                            $cellAdjustments[] = ['trait' => $code, 'index' => $i + 1, 'slot' => $cell['slot'], 'by' => $cell['by'], 'teacher' => $cell['teacher'],
                                'rating' => $cell['override']['rating'], 'reason' => $cell['override']['reason']];
                        }
                    }
                    $traitComplete = count($fromTeachers) >= $minRaters;
                } else {
                    $cells = array_pad(array_slice($ratings[$s['id']][$code] ?? [], 0, 7), 7, null);
                    $summary = $this->c->characterTraitSummary(array_values(array_filter($cells)));
                    $byTrait[$code] = ['ratings' => $cells, 'source' => 'manual', 'raters' => count(array_filter($cells)), 'extra' => 0, 'by' => []] + $summary;
                    $traitComplete = count(array_filter($cells)) === 7;
                }
                // The adviser's own Mode for this trait wins over the computed one. It also settles completeness:
                // the adviser has taken responsibility for the trait, so it no longer waits for more raters.
                $byTrait[$code]['computed_mode'] = $summary['mode'];
                $traitOverride = $data['character_trait_overrides'][$s['id']][$code] ?? null;
                $byTrait[$code]['override'] = $traitOverride ? ['rating' => $traitOverride['rating'], 'reason' => $traitOverride['reason']] : null;
                if ($traitOverride) {
                    $byTrait[$code]['mode'] = $traitOverride['rating'];
                    $traitAdjustments[] = ['trait' => $code, 'computed' => $summary['mode'], 'rating' => $traitOverride['rating'], 'reason' => $traitOverride['reason']];
                }
                $complete = $complete && ($traitComplete || $traitOverride !== null);
                $modes[] = $byTrait[$code]['mode'];
            }
            // The adviser's overall rating (e.g. per a DO memo) replaces the computed mode; the E/VG/NI counts stay as computed.
            $override = $data['character_overrides'][$s['id']] ?? null;
            $overall = $this->c->characterOverall($modes);
            if ($override) {
                $overall['mode'] = $override['rating'];
            }
            $rows[$s['sex']][] = [
                'student_id' => $s['id'], 'no' => count($rows[$s['sex']]) + 1, 'name' => $s['name'],
                'traits' => $byTrait, 'summary' => $overall, 'complete' => $complete,
                'override' => $override ? ['rating' => $override['rating'], 'memo_ref' => $override['memo_ref'], 'reason' => $override['reason']] : null,
                'cell_adjustments' => $cellAdjustments,
                'trait_adjustments' => $traitAdjustments,
                'source' => $sourced ? 'teachers' : 'manual',
                'raters' => (int) ($teacher['raters'][$s['id']] ?? 0),
                // board columns of teachers whose record includes this scholar — the only ones a cell override can target
                'slots' => array_map('strval', array_keys($teacher['roster'][$s['id']] ?? [])),
            ];
        }

        return [
            'traits' => self::TRAITS, 'males' => $rows['M'], 'females' => $rows['F'],
            'min_raters' => $minRaters, 'board' => $teacher['board'] ?? [],
        ];
    }
}
