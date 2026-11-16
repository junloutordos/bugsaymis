<?php

namespace App\Services\Atlas\Dyna\Tools;

use App\Models\EmployeeIPCR;
use App\Models\HR\DtrRecord;
use App\Models\User;

class GetEmployeeInfoTool implements DynaTool
{
    public function name(): string { return 'get_employee_info'; }

    public function description(): string
    {
        return 'Returns one employee\'s profile: position, division/office, status, salary grade/step, '
             . 'latest DTR attendance status, and current-period IPCR status. Requires HR employee access.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'required' => ['identifier'],
            'properties' => [
                'identifier' => ['type' => 'string', 'description' => 'Employee name (any order, with or without middle name or title), nickname, email or employee number.'],
            ],
        ];
    }

    public function execute(User $user, array $input): array
    {
        if (! app(\App\Services\Atlas\Dyna\DynaScope::class)->allows($user, 'hr.employees.manage')) {
            throw new \RuntimeException('This account does not have HR employee access.');
        }

        $found = app(\App\Services\Atlas\Dyna\EmployeeFinder::class)->find($user, (string) $input['identifier'], 'hr.employees.manage');
        if ($found['status'] === 'ambiguous') {
            return ['clarify' => 'More than one employee matches. Ask which one is meant.', 'candidates' => $found['candidates']];
        }
        if ($found['status'] === 'none') {
            return ['note' => "No employee found matching \"{$input['identifier']}\" in your accessible scope."];
        }
        $employee = $found['user']->load(['division', 'office']);

        $latestDtr = DtrRecord::where('user_id', $employee->id)->orderByDesc('work_date')->first();
        $currentIpcr = EmployeeIPCR::where('user_id', $employee->id)->orderByDesc('rating_period_id')->first();

        return [
            'name' => $employee->name,
            'position' => $employee->position,
            'division' => $employee->division?->division_name,
            'status' => $employee->status,
            'salary_grade' => $employee->salary_grade,
            'salary_step' => $employee->salary_step,
            'latest_dtr_status' => $latestDtr?->attendance_status,
            'latest_dtr_date' => $latestDtr?->work_date?->format('Y-m-d'),
            'current_ipcr_status' => $currentIpcr?->status,
            'current_ipcr_rating' => $currentIpcr?->final_adjectival_rating,
        ];
    }
}
