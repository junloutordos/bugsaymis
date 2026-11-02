<?php

namespace App\Services\Payroll\Workbench;

use App\Models\HR\EmployeeProfile;
use App\Models\Payroll\PayrollItem;
use App\Models\Payroll\PayrollSalaryBasis;
use App\Models\User;
use App\Services\AuditLogger;
use Carbon\Carbon;
use InvalidArgumentException;

/**
 * Monthly basic salary lookup for the payroll workbench and HR Lates & Undertime.
 * Order: Salary Basis effective on the date → employee_profiles.monthly_rate →
 * latest uploaded payroll_items basic salary → null (entered by hand on the row).
 */
class SalaryBasisService
{
    public const PLANTILLA = ['Plantilla Teaching', 'Plantilla Non-Teaching'];

    /** @return array{amount: float, source: string, ref: string}|null */
    public function resolve(User $user, Carbon $on): ?array
    {
        $basis = PayrollSalaryBasis::where('user_id', $user->id)
            ->whereDate('effective_from', '<=', $on->toDateString())
            ->orderByDesc('effective_from')->orderByDesc('id')
            ->first();

        if ($basis && (float) $basis->monthly_rate > 0) {
            return [
                'amount' => (float) $basis->monthly_rate,
                'source' => 'salary_basis',
                'ref'    => 'from '.$basis->effective_from->toDateString(),
            ];
        }

        $profileRate = (float) EmployeeProfile::where('user_id', $user->id)->value('monthly_rate');
        if ($profileRate > 0) {
            return ['amount' => $profileRate, 'source' => 'profile', 'ref' => 'employee profile'];
        }

        $item = PayrollItem::where('matched_user_id', $user->id)
            ->where('basic_salary', '>', 0)
            ->where(fn ($q) => $q->where('year', '<', $on->year)
                ->orWhere(fn ($same) => $same->where('year', $on->year)->where('month', '<=', $on->month)))
            ->orderByDesc('year')->orderByDesc('month')
            ->first(['basic_salary', 'year', 'month']);

        if ($item) {
            return [
                'amount' => (float) $item->basic_salary,
                'source' => 'payroll_upload',
                'ref'    => sprintf('%04d-%02d', $item->year, $item->month),
            ];
        }

        return null;
    }

    public function set(User $user, float $rate, Carbon $effectiveFrom, string $reason, ?int $by, ?int $grade = null, ?int $step = null): PayrollSalaryBasis
    {
        if (trim($reason) === '') {
            throw new InvalidArgumentException('A reason is required to change a salary basis.');
        }
        if ($rate <= 0) {
            throw new InvalidArgumentException('Monthly rate must be greater than zero.');
        }

        $basis = PayrollSalaryBasis::create([
            'user_id'        => $user->id,
            'monthly_rate'   => round($rate, 2),
            'salary_grade'   => $grade,
            'salary_step'    => $step,
            'effective_from' => $effectiveFrom->toDateString(),
            'source'         => 'manual',
            'note'           => trim($reason),
            'created_by'     => $by,
        ]);

        AuditLogger::log([
            'action'         => 'payroll_salary_basis_set',
            'auditable_type' => PayrollSalaryBasis::class,
            'auditable_id'   => $basis->id,
            'new_values'     => ['user_id' => $user->id, 'monthly_rate' => $basis->monthly_rate, 'effective_from' => $basis->effective_from->toDateString(), 'reason' => trim($reason)],
        ]);

        return $basis;
    }

    /**
     * One Salary Basis per active Plantilla employee from their latest uploaded monthly salary.
     * Idempotent: employees who already have a basis are skipped.
     *
     * @return array{would_create: int, created: int, skipped: int, rows: array<int,array>}
     */
    public function seedFromPayrollItems(bool $apply): array
    {
        $users = User::whereIn('emp_category', self::PLANTILLA)->where('status', '<>', 'inactive')->get(['id', 'name']);
        $have  = PayrollSalaryBasis::whereIn('user_id', $users->pluck('id'))->pluck('user_id')->flip();

        $out = ['would_create' => 0, 'created' => 0, 'skipped' => 0, 'rows' => []];
        foreach ($users as $u) {
            if ($have->has($u->id)) {
                $out['skipped']++;
                continue;
            }
            $item = PayrollItem::where('matched_user_id', $u->id)->where('basic_salary', '>', 0)
                ->orderByDesc('year')->orderByDesc('month')->first(['basic_salary', 'year', 'month']);
            if (! $item) {
                $out['skipped']++;
                continue;
            }
            $out['would_create']++;
            $row = ['user_id' => $u->id, 'name' => $u->name, 'monthly_rate' => (float) $item->basic_salary, 'effective_from' => sprintf('%04d-%02d-01', $item->year, $item->month)];
            $out['rows'][] = $row;
            if ($apply) {
                PayrollSalaryBasis::create([
                    'user_id' => $u->id, 'monthly_rate' => $row['monthly_rate'], 'effective_from' => $row['effective_from'],
                    'source' => 'payroll_upload', 'note' => 'Seeded from latest payroll upload',
                ]);
                $out['created']++;
            }
        }

        if ($apply && $out['created'] > 0) {
            AuditLogger::log(['action' => 'payroll_salary_basis_seeded', 'new_values' => ['created' => $out['created']]]);
        }

        return $out;
    }
}
