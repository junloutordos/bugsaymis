<?php

namespace App\Services\Atlas\Dyna\Tools;

use App\Models\Discipline\DisciplineCase;
use App\Models\Registrar\StudentEnrollment;
use App\Models\User;

class GetStudentInfoTool implements DynaTool
{
    public function name(): string { return 'get_student_info'; }

    public function description(): string
    {
        return 'Returns one student\'s profile: enrollment status, grade/section, and attendance summary. '
             . 'Discipline history is included only if the requester also has discipline access. Requires student enrollment view access.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'required' => ['identifier'],
            'properties' => [
                'identifier' => ['type' => 'string', 'description' => 'Student name or system ID.'],
            ],
        ];
    }

    public function execute(User $user, array $input): array
    {
        if (! app(\App\Services\Atlas\Dyna\DynaScope::class)->allows($user, 'students.enrollment.view')) {
            throw new \RuntimeException('This account does not have student enrollment access.');
        }

        $found = app(\App\Services\Atlas\Dyna\StudentFinder::class)->find((string) $input['identifier']);
        if ($found['status'] === 'ambiguous') {
            return ['clarify' => 'More than one student matches. Ask which one is meant.', 'candidates' => $found['candidates']];
        }
        if ($found['status'] === 'none') {
            return ['note' => "No student found matching \"{$input['identifier']}\"."];
        }
        $student = $found['student'];

        $enrollment = StudentEnrollment::where('student_id', $student->id)->latest('id')->first();

        $result = [
            'name' => $student->full_name,
            'enrollment_status' => $enrollment?->status,
            'grade_level' => $enrollment?->grade_level,
        ];

        if (app(\App\Services\Atlas\Dyna\DynaScope::class)->allows($user, 'discipline.view')) {
            $sensitive = app(\App\Services\Atlas\Dyna\DynaSensitiveRecords::class);
            if ($sensitive->shared()) {
                $result['discipline_cases'] = DisciplineCase::where('student_id', $student->id)
                    ->get(['case_no', 'status', 'threat_level', 'nature_of_offense'])
                    ->toArray();
            } else {
                $result['withheld'] = $sensitive->notice(['discipline']);
            }
        }

        return $result;
    }
}
