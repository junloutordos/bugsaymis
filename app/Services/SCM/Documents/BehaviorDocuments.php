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

    /** @param array<int,array<string,list<?string>>> $ratings */
    public function characterRating(array $data, array $ratings): array
    {
        $rows = ['M' => [], 'F' => []];
        foreach ($data['students'] as $s) {
            $byTrait = [];
            $modes = [];
            $filled = 0;
            foreach (self::TRAITS as $t) {
                $cells = array_pad(array_slice($ratings[$s['id']][$t['code']] ?? [], 0, 7), 7, null);
                $summary = $this->c->characterTraitSummary(array_values(array_filter($cells)));
                $byTrait[$t['code']] = ['ratings' => $cells] + $summary;
                $modes[] = $summary['mode'];
                $filled += count(array_filter($cells));
            }
            $rows[$s['sex']][] = [
                'student_id' => $s['id'], 'no' => count($rows[$s['sex']]) + 1, 'name' => $s['name'],
                'traits' => $byTrait, 'summary' => $this->c->characterOverall($modes), 'complete' => $filled === 49,
            ];
        }

        return ['traits' => self::TRAITS, 'males' => $rows['M'], 'females' => $rows['F']];
    }
}
