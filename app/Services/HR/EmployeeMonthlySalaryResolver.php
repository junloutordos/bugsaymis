<?php

namespace App\Services\HR;

use App\Models\SalaryGrade;
use App\Models\User;
use App\Services\Payroll\Workbench\SalaryBasisService;

/**
 * Where an employee's monthly basic salary comes from. 1: the payroll workbench's
 * SalaryBasisService (Salary Basis → profile rate → latest cashier upload, so HR and Payroll
 * can never disagree); 2: users.salary_grade/salary_step against the CURRENT salary_grades tranche
 *      (never salary_schedules — that table is a stale 2023 schedule);
 *   3. otherwise null — HR enters the salary manually on the workbench row.
 */
class EmployeeMonthlySalaryResolver
{
    public function __construct(private SalaryBasisService $basis)
    {
    }

    /** @return array{amount: float, source: string, ref: string}|null */
    public function resolve(User $user, int $year, int $month): ?array
    {
        $found = $this->basis->resolve($user, \Carbon\Carbon::create($year, $month, 1)->endOfMonth());
        if ($found) {
            return $found;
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
