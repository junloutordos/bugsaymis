<?php

namespace App\Services\Payroll\Workbench;

use App\Models\HR\Holiday;
use App\Models\HR\LeaveApplication;
use App\Models\HR\LeaveTardinessDeduction;
use App\Models\User;
use Carbon\Carbon;

/**
 * Lates / leave-without-pay input for a payroll month M, read from the PREVIOUS month's
 * attendance (the sheet's rule: "PERA and LAWOP computation shall be based on previous
 * month's attendance").
 *
 * - Tardiness: the latest POSTED leave_tardiness_deductions row for (user, M-1). A draft, or a
 *   voided row with no later posted revision, feeds zero and `posted=false`.
 * - Leave without pay: approved `is_without_pay` leave dates inside M-1 (Mon–Fri, not holidays).
 *   Investigation: DTR rows synced from leave carry no late/undertime minutes, so minutes and
 *   leave days only overlap when a without-pay leave date also has a non-excluded
 *   Lates & Undertime line — those dates are left to the minutes deduction, never counted twice.
 *   Half-day filings are scaled by days_applied / number of dates.
 * - Unexcused full-day absences with no filed leave are NOT auto-fed (Accounting adjusts
 *   TARDINESS_LAWOP by hand in Phase 1).
 */
class PayrollFeedService
{
    public function __construct(private SalaryBasisService $salary)
    {
    }

    /** @return array{0:int,1:int} [year, month] of the attendance month for payroll month M */
    public function attendanceMonth(int $year, int $month): array
    {
        $d = Carbon::create($year, $month, 1)->subMonth();

        return [$d->year, $d->month];
    }

    /**
     * @return array{tardiness_amount: float, lwop_days: float, leave_lwop_days: float, leave_lwop_amount: float, posted: bool, ltd_id: ?int}
     */
    public function forUser(User $user, int $year, int $month, ?float $monthlySalary = null): array
    {
        [$ay, $am] = $this->attendanceMonth($year, $month);

        $ltd = LeaveTardinessDeduction::where('user_id', $user->id)->where('year', $ay)->where('month', $am)
            ->where('status', 'posted')->orderByDesc('revision')->first();

        $tardiness = $ltd ? round((float) $ltd->salary_deduction_amount, 2) : 0.0;
        $ltdLwop   = $ltd ? round((float) $ltd->lwop_days, 3) : 0.0;

        $leaveDays = $this->leaveWithoutPayDays($user, $ay, $am, $ltd);

        $leaveAmount = 0.0;
        if ($leaveDays > 0) {
            $salary = $monthlySalary ?? ($this->salary->resolve($user, Carbon::create($year, $month, 1)->endOfMonth())['amount'] ?? null);
            if ($salary) {
                $leaveAmount = round($leaveDays * round($salary / (int) config('payroll.divisor'), 2), 2);
            }
        }

        return [
            'tardiness_amount'  => $tardiness,
            'lwop_days'         => round($ltdLwop + $leaveDays, 3),
            'leave_lwop_days'   => $leaveDays,
            'leave_lwop_amount' => $leaveAmount,
            'posted'            => $ltd !== null,
            'ltd_id'            => $ltd?->id,
        ];
    }

    private function leaveWithoutPayDays(User $user, int $year, int $month, ?LeaveTardinessDeduction $ltd): float
    {
        $from = Carbon::create($year, $month, 1)->startOfDay();
        $to   = $from->copy()->endOfMonth()->startOfDay();

        $apps = LeaveApplication::where('user_id', $user->id)->where('status', 'approved')->where('is_without_pay', true)->get();
        if ($apps->isEmpty()) {
            return 0.0;
        }

        // Active holidays that fall on a payroll-month date (yearly repeats included).
        // A whole-day holiday is not charged; a half-day / time-range holiday leaves
        // only the part of the day still expected to be worked as leave without pay.
        $holidays = Holiday::where('is_active', true)->get()
            ->filter(fn (Holiday $h) => $h->appliesToEmployee($user->emp_category));
        $workedFraction = function (Carbon $d) use ($holidays): float {
            $fraction = 1.0;
            foreach ($holidays as $h) {
                if (! $h->appliesOn($d)) {
                    continue;
                }
                if (! $h->isPartial()) {
                    return 0.0;
                }
                if ($h->excusesWork()) {
                    $fraction = min($fraction, $h->workedFraction());
                }
            }

            return $fraction;
        };

        $minuteDates = $ltd
            ? $ltd->lines()->where('is_excluded', false)->pluck('work_date')->map(fn ($d) => Carbon::parse($d)->toDateString())->flip()
            : collect();

        $total = 0.0;
        foreach ($apps as $app) {
            $dates = collect($app->leaveDates());
            if ($dates->isEmpty()) {
                continue;
            }
            $factor = ($app->days_applied > 0 && $app->days_applied < $dates->count()) ? $app->days_applied / $dates->count() : 1.0;

            $count = $dates->sum(function ($ds) use ($from, $to, $workedFraction, $minuteDates) {
                $d = Carbon::parse($ds)->startOfDay();

                if (! $d->betweenIncluded($from, $to) || ! $d->isWeekday() || $minuteDates->has($d->toDateString())) {
                    return 0.0;
                }

                return $workedFraction($d);
            });

            $total += $count * $factor;
        }

        return round($total, 3);
    }
}
