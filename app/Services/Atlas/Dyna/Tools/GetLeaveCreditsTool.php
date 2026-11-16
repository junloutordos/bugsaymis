<?php

namespace App\Services\Atlas\Dyna\Tools;

use App\Models\User;
use App\Services\Atlas\Dyna\EmployeeFinder;

/** Leave credits of an employee: the asker's own, or (within their scope) another employee's, using the same balances as the leave module. */
class GetLeaveCreditsTool implements DynaTool
{
    private const MANAGE = ['hr.leave.credits.view', 'hr.employee.manage'];

    public function name(): string { return 'get_leave_credits'; }

    public function description(): string
    {
        return 'Leave credits (earned, used and balance per leave type) for a year. Pass employee (name in any order, nickname, email or number) '
             . 'to look up someone else: HR, the Administrator and OCD may ask about anyone, a Division Chief or CID Chief about their division. '
             . 'Without employee it is the user\'s own.';
    }

    public function inputSchema(): array
    {
        return ['type' => 'object', 'properties' => [
            'employee' => ['type' => 'string'], 'year' => ['type' => 'integer', 'description' => 'Calendar year. Default this year.'],
        ]];
    }

    public function execute(User $user, array $input): array
    {
        $subject = $user;
        if (! empty($input['employee'])) {
            $found = app(EmployeeFinder::class)->find($user, (string) $input['employee'], self::MANAGE);
            if ($found['status'] === 'ambiguous') {
                return ['clarify' => 'More than one employee matches. Ask which one is meant.', 'candidates' => $found['candidates']];
            }
            if ($found['status'] === 'none') {
                return ['note' => "No employee found matching \"{$input['employee']}\" in your accessible scope."];
            }
            $subject = $found['user'];
        }

        $out = app(GetMyLeaveCreditsTool::class)->execute($subject, array_intersect_key($input, ['year' => 1]));
        $out['employee'] = $subject->name;
        foreach ($out['ui'] ?? [] as $i => $card) {
            if (($card['type'] ?? '') === 'table' && $subject->id !== $user->id) {
                $out['ui'][$i]['title'] = $subject->name.' leave credits';
            }
        }

        return $out;
    }
}
