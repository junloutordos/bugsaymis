<?php

namespace App\Services\Payroll\Workbench;

use App\Models\HR\DtrRecord;
use App\Models\HR\EmployeeProfile;
use App\Models\HR\LeaveTardinessDeduction;
use App\Models\HR\ServiceRecordEntry;
use App\Models\Payroll\PayrollComponent;
use App\Models\Payroll\PayrollLineAmount;
use App\Models\Payroll\PayrollLoan;
use App\Models\Payroll\PayrollPeriod;
use App\Models\Payroll\PayrollPeriodLine;
use Carbon\Carbon;

/**
 * Review flags per payroll line. Stored in payroll_period_lines.flags_json as
 * [{code, severity: info|warn|error, message}] so the grid can show chips without recomputing.
 */
class PayrollFlagService
{
    public function __construct(private PayrollLoanService $loans)
    {
    }

    /**
     * Rule-based flags that need only the line itself (and last month's line).
     *
     * @return array<int, array{code: string, severity: string, message: string}>
     */
    public function forLine(PayrollPeriodLine $line, ?PayrollPeriodLine $previous): array
    {
        $flags = [];
        $gross = (float) $line->gross;
        $net   = (float) $line->net;

        if ($line->salary_source === null && $line->exists) {
            $flags[] = $this->flag('missing_salary', 'error', 'No salary on file — set a Salary Basis or enter the rate.');
        }
        if ($net < 0) {
            $flags[] = $this->flag('negative_net', 'error', 'Deductions exceed gross pay.');
        } elseif ($gross > 0 && $net < $gross * 0.25) {
            $flags[] = $this->flag('low_net', 'warn', 'Net pay is under 25% of gross.');
        }
        if ($previous && (float) $previous->net != 0.0) {
            $change = abs($net - (float) $previous->net) / abs((float) $previous->net);
            if ($change > (float) config('payroll.flag_change_threshold') + 1e-9) {
                $flags[] = $this->flag('net_change', 'warn', 'Net pay changed '.round($change * 100).'% from last month.');
            }
        }
        if ($line->exists && $line->amounts()->where('origin', 'override')->exists()) {
            $flags[] = $this->flag('has_override', 'info', 'Has a hand-overridden amount.');
        }

        return $flags;
    }

    public function applyToPeriod(PayrollPeriod $period, ?int $userId = null): void
    {
        $lines = $period->lines()->when($userId, fn ($q) => $q->where('user_id', $userId))->get();
        if ($lines->isEmpty()) {
            return;
        }

        $userIds = $lines->pluck('user_id');
        $from = Carbon::create($period->year, $period->month, 1)->startOfDay();
        $to   = $from->copy()->endOfMonth();
        $af   = Carbon::create($period->attendance_year, $period->attendance_month, 1)->startOfDay();
        $at   = $af->copy()->endOfMonth();

        $previous = PayrollPeriodLine::whereIn('period_id', PayrollPeriod::where('year', $af->year)->where('month', $af->month)->pluck('id'))
            ->whereIn('user_id', $userIds)->get()->keyBy('user_id');

        $hired = EmployeeProfile::whereIn('user_id', $userIds)->whereBetween('appointment_date', [$from->toDateString(), $to->toDateString()])->pluck('user_id')->flip();
        $left  = ServiceRecordEntry::whereIn('user_id', $userIds)->whereBetween('separation_date', [$from->toDateString(), $to->toDateString()])->pluck('user_id')->flip();

        $withMinutes = DtrRecord::whereIn('user_id', $userIds)->whereBetween('work_date', [$af->toDateString(), $at->toDateString()])
            ->whereRaw('(late_minutes + undertime_minutes) > 0')->distinct()->pluck('user_id');
        $posted = LeaveTardinessDeduction::where('year', $af->year)->where('month', $af->month)->where('status', 'posted')
            ->whereIn('user_id', $withMinutes)->distinct()->pluck('user_id');
        $unposted = $withMinutes->diff($posted)->flip();

        // loans: hand-typed cells that differ from the schedule, and loans ending / overdue
        $month = Carbon::create($period->year, $period->month, 1);
        $loanComps = PayrollComponent::where('calc', 'loan')->pluck('id');
        $schedule = $this->loans->scheduledMap($month, $userIds->all());
        $manualLoanCells = PayrollLineAmount::whereIn('line_id', $lines->pluck('id'))->whereIn('component_id', $loanComps)->where('origin', 'manual')->get()->groupBy('line_id');
        $activeLoans = PayrollLoan::whereIn('user_id', $userIds)->where('status', 'active')->get()->groupBy('user_id');

        foreach ($lines as $line) {
            $flags = $this->forLine($line, $previous->get($line->user_id));
            foreach ($manualLoanCells->get($line->id) ?? [] as $cell) {
                $planned = (float) ($schedule[$line->user_id][$cell->component_id] ?? 0);
                if (round((float) $cell->amount, 2) !== round($planned, 2)) {
                    $flags[] = $this->flag('loan_not_applied', 'warn', 'A loan amount was typed by hand and differs from the loans ledger.');
                    break;
                }
            }
            foreach ($activeLoans->get($line->user_id) ?? [] as $loan) {
                $overdue = $loan->end_period && $loan->end_period->lt($month->copy()->startOfMonth());
                $endsNow = $loan->isScheduledFor($month) && (($loan->end_period && $loan->end_period->isSameMonth($month))
                    || ($loan->balance !== null && (float) $loan->balance <= (float) $loan->monthly_amortization));
                if ($overdue) {
                    $flags[] = $this->flag('loan_ending', 'warn', 'A loan is past its end date but still active — complete it or extend it.');
                    break;
                }
                if ($endsNow) {
                    $flags[] = $this->flag('loan_ending', 'info', 'A loan makes its last payment this month.');
                    break;
                }
            }
            if ($hired->has($line->user_id)) {
                $flags[] = $this->flag('new_hire', 'info', 'Joined this month — salary prorated by working days.');
            }
            if ($left->has($line->user_id)) {
                $flags[] = $this->flag('separation', 'info', 'Separated this month — salary prorated by working days.');
            }
            if ($unposted->has($line->user_id)) {
                $flags[] = $this->flag('lates_not_posted', 'warn', 'Lates & Undertime for the previous month is not posted.');
            }
            foreach ((array) $line->flags_json as $old) {
                if (($old['code'] ?? null) === 'not_on_roster') {
                    $flags[] = $old;
                }
            }

            $line->update(['flags_json' => $flags]);
        }
    }

    private function flag(string $code, string $severity, string $message): array
    {
        return ['code' => $code, 'severity' => $severity, 'message' => $message];
    }
}
