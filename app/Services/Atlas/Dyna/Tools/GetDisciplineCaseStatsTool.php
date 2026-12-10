<?php

namespace App\Services\Atlas\Dyna\Tools;

use App\Models\Discipline\DisciplineCase;
use App\Models\User;

class GetDisciplineCaseStatsTool implements DynaTool
{
    public function name(): string { return 'get_discipline_case_stats'; }

    public function description(): string
    {
        return 'Returns discipline case data. Without student_identifier: aggregate counts by status and threat level. '
             . 'With student_identifier (name or ID): that specific student\'s case list. Requires discipline access.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'student_identifier' => [
                    'type' => 'string',
                    'description' => 'Optional — a student name or ID to look up that specific student\'s discipline cases instead of aggregate counts.',
                ],
            ],
        ];
    }

    public function execute(User $user, array $input): array
    {
        if (! app(\App\Services\Atlas\Dyna\DynaScope::class)->allows($user, 'discipline.view')) {
            throw new \RuntimeException('This account does not have discipline access.');
        }

        if (! empty($input['student_identifier'])) {
            $sensitive = app(\App\Services\Atlas\Dyna\DynaSensitiveRecords::class);
            if (! $sensitive->shared()) {
                return ['withheld' => $sensitive->notice(['discipline'])];
            }

            return $this->individualCases($input['student_identifier']);
        }

        return [
            'byStatus' => DisciplineCase::query()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status')->toArray(),
            'byThreatLevel' => DisciplineCase::query()->selectRaw('threat_level, count(*) as total')->groupBy('threat_level')->pluck('total', 'threat_level')->toArray(),
        ];
    }

    private function individualCases(string $identifier): array
    {
        $found = app(\App\Services\Atlas\Dyna\StudentFinder::class)->find((string) $identifier);
        if ($found['status'] === 'ambiguous') {
            return ['clarify' => 'More than one student matches. Ask which one is meant.', 'candidates' => $found['candidates']];
        }
        if ($found['status'] === 'none') {
            return ['cases' => [], 'note' => "No student found matching \"{$identifier}\"."];
        }
        $student = $found['student'];

        $cases = DisciplineCase::where('student_id', $student->id)->get([
            'case_no', 'status', 'threat_level', 'nature_of_offense', 'incident_date', 'resolution', 'sanction',
        ]);

        return [
            'student' => $student->full_name,
            'cases' => $cases->toArray(),
        ];
    }
}
