<?php

namespace App\Services\HR;

use App\Models\Payroll\PayrollItem;
use App\Models\SalaryGrade;
use App\Models\User;

/**
 * Where an employee's monthly basic salary comes from (verified against prod 2026-09-21):
 *   1. the latest cashier-upload payroll item with basic_salary > 0 at or before the month
 *      (the salary accounting actually pays);
 *   2. users.salary_grade/salary_step against the CURRENT salary_grades tranche
 *      (never salary_schedules — that table is a stale 2023 schedule);
 *   3. otherwise null — HR enters the salary manually on the workbench row.
 */
class EmployeeMonthlySalaryResolver
{
    /** @return array{amount: float, source: string, ref: string}|null */
    public function resolve(User $user, int $year, int $month): ?array
    {
        $item = PayrollItem::where('matched_user_id', $user->id)
            ->where('basic_salary', '>', 0)
            ->where(fn ($q) => $q->where('year', '<', $year)
                ->orWhere(fn ($same) => $same->where('year', $year)->where('month', '<=', $month)))
            ->orderByDesc('year')
            ->orderByDesc('month')
            ->first(['basic_salary', 'year', 'month']);

        if ($item) {
            return [
                'amount' => (float) $item->basic_salary,
                'source' => 'payroll_upload',
                'ref'    => sprintf('%04d-%02d', $item->year, $item->month),
            ];
        }

        if ($user->salary_grade && $user->salary_step) {
            $rate = SalaryGrade::rateFor((int) $user->salary_grade, (int) $user->salary_step);

            if ($rate !== null && (float) $rate > 0) {
                return [
                    'amount' => (float) $rate,
                    'source' => 'salary_grade',
                    'ref'    => "SG{$user->salary_grade}-{$user->salary_step}",
                ];
            }
        }

        return null;
    }
}
