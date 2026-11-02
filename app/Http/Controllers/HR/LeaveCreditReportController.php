<?php

namespace App\Http\Controllers\HR;

use App\Http\Controllers\Controller;
use App\Models\HR\LeaveCredit;
use App\Models\HR\LeaveCreditTransaction;
use App\Models\HR\LeaveTardinessDeduction;
use App\Models\HR\LeaveType;
use App\Models\User;
use App\Services\HR\LeaveCreditLedgerService;
use App\Services\HR\LeaveCreditService;
use App\Support\HR\HabitualTardinessQuery;
use Illuminate\Http\Request;
use Inertia\Inertia;

class LeaveCreditReportController extends Controller
{
    // ── 1. Leave Credit Ledger ────────────────────────────────────────────────

    /**
     * GET /hr/reports/leave-credits/ledger
     * Employee directory (balances per employee) with an "All Transactions" tab.
     * Each employee links to the per-employee Full Ledger (hr.leave-credits.ledger).
     */
    public function ledger(Request $request, LeaveCreditLedgerService $ledger)
    {
        $this->authorize('hr.leave.credits.reports');

        $filters = $request->validate(LeaveCreditLedgerService::rules());

        return Inertia::render('HR/Leave/Reports/Ledger', $ledger->directoryPage($filters));
    }

    // ── 2. Monthly Accrual Report ─────────────────────────────────────────────

    /**
     * GET /hr/reports/leave-credits/accrual
     * Shows which employees received accruals per month, grouped by month.
     */
    public function accrual(Request $request)
    {
        $this->authorize('hr.leave.credits.reports');

        $year  = (int) $request->input('year', now()->year);
        $month = $request->input('month'); // null = all months

        $query = LeaveCreditTransaction::with(['user', 'leaveType'])
            ->where('year', $year)
            ->where('type', 'ACCRUAL')
            ->whereHas('user', fn ($q) => $this->notCos($q))
            ->orderBy('created_at');

        if ($month) $query->whereMonth('created_at', $month);

        // Per-month summary: count of employees accrued + total days
        $monthlySummary = LeaveCreditTransaction::where('year', $year)
            ->where('type', 'ACCRUAL')
            ->whereHas('user', fn ($q) => $this->notCos($q))
            ->when($month, fn ($q) => $q->whereMonth('created_at', $month))
            ->selectRaw('MONTH(created_at) as month, leave_type_id, COUNT(DISTINCT user_id) as employees, SUM(amount) as total_days')
            ->groupBy('month', 'leave_type_id')
            ->with('leaveType')
            ->get();

        // Build month → {VL: {employees, total}, SL: {...}} map
        $monthMap = [];
        foreach ($monthlySummary as $row) {
            $m    = str_pad($row->month, 2, '0', STR_PAD_LEFT);
            $code = $row->leaveType?->code ?? '?';
            $monthMap[$m][$code] = [
                'employees'  => $row->employees,
                'total_days' => round((float) $row->total_days, 4),
            ];
        }

        $rows = $query->paginate(\App\Support\PerPage::resolve(50))->withQueryString();

        return Inertia::render('HR/Leave/Reports/Accrual', [
            'rows'         => $rows,
            'monthMap'     => $monthMap,
            'year'         => $year,
            'month'        => $month,
            'years'        => range(now()->year, max(now()->year - 5, 2024)),
            'months'       => [
                '01' => 'January',  '02' => 'February', '03' => 'March',
                '04' => 'April',    '05' => 'May',       '06' => 'June',
                '07' => 'July',     '08' => 'August',    '09' => 'September',
                '10' => 'October',  '11' => 'November',  '12' => 'December',
            ],
            'filters'      => $request->only('year', 'month'),
        ]);
    }

    // ── 3. Leave Utilization Report ───────────────────────────────────────────

    /**
     * GET /hr/reports/leave-credits/utilization
     * Per-employee summary: earned, used, balance, utilization rate.
     * Filterable by year, emp_category, leave type.
     */
    public function utilization(Request $request)
    {
        $this->authorize('hr.leave.credits.reports');

        $year        = (int) $request->input('year', now()->year);
        $category    = $request->input('emp_category');
        $leaveTypeId = $request->input('leave_type_id');

        $query = LeaveCredit::with(['user', 'leaveType'])
            ->where('year', $year)
            ->whereHas('user', fn ($q) => $this->notCos($q->whereNotNull('emp_category')))
            ->orderBy(
                User::select('name')->whereColumn('users.id', 'leave_credits.user_id')->limit(1)
            );

        if ($leaveTypeId) $query->where('leave_type_id', $leaveTypeId);

        if ($category) {
            $query->whereHas('user', fn ($q) => $q->where('emp_category', $category));
        }

        $credits = $query->paginate(\App\Support\PerPage::resolve(40))->withQueryString();

        // Overall aggregates (unfiltered by pagination)
        $aggregates = LeaveCredit::where('year', $year)
            ->whereHas('user', fn ($q) => $this->notCos($q))
            ->when($leaveTypeId, fn ($q) => $q->where('leave_type_id', $leaveTypeId))
            ->when($category, fn ($q) => $q->whereHas('user', fn ($u) => $u->where('emp_category', $category)))
            ->selectRaw('
                leave_type_id,
                SUM(earned + carried_over) as total_available,
                SUM(used)                  as total_used,
                SUM(forfeited)             as total_forfeited,
                SUM(monetized)             as total_monetized,
                SUM(balance)               as total_balance,
                COUNT(*)                   as employee_count
            ')
            ->groupBy('leave_type_id')
            ->with('leaveType')
            ->get();

        return Inertia::render('HR/Leave/Reports/Utilization', [
            'credits'    => $credits,
            'aggregates' => $aggregates,
            'leaveTypes' => LeaveType::where('is_active', true)->orderBy('sort_order')->get(['id', 'code', 'name']),
            'categories' => LeaveCreditService::CREDIT_ADMIN_CATEGORIES,
            'filters'    => $request->only('year', 'emp_category', 'leave_type_id'),
            'year'       => $year,
            'years'      => range(now()->year, max(now()->year - 5, 2024)),
        ]);
    }

    // ── 4. Habitual Tardiness Watchlist (CSC MC 23 s.1998) ────────────────────

    /**
     * GET /hr/reports/leave-credits/habitual-tardiness
     * Flags employees hitting 10+ late days in a month, repeated per CSC MC 23. HR reference
     * only — no automated action. Posted deductions only; both Track A and Track B are eligible.
     */
    public function habitualTardiness(Request $request)
    {
        $this->authorize('hr.leave.credits.reports');

        $year = (int) $request->input('year', now()->year);

        $qualifying = LeaveTardinessDeduction::with('user')
            ->where('year', $year)
            ->where('status', 'posted')
            ->where('days_late', '>=', 10)
            ->get()
            ->groupBy('user_id');

        $rows = $qualifying->map(function ($deductions) {
            $months = $deductions->map(fn ($d) => ['month' => (int) $d->month, 'days_late' => (int) $d->days_late])
                ->sortBy('month')->values();

            $result = HabitualTardinessQuery::evaluate($months);

            return $result['flagged'] ? [
                'user'    => $deductions->first()->user->only('id', 'name', 'badge_id', 'position', 'emp_category'),
                'months'  => $months->all(),
                'trigger' => $result['trigger'],
            ] : null;
        })->filter()->sortBy('user.name')->values();

        return Inertia::render('HR/Leave/Reports/HabitualTardiness', [
            'rows'    => $rows,
            'year'    => $year,
            'years'   => range(now()->year, max(now()->year - 5, 2024)),
            'filters' => $request->only('year'),
        ]);
    }

    /** Constrain a users relation to non-COS (uncategorised users stay in). */
    private function notCos($users)
    {
        return $users->where(fn ($w) => $w->whereNull('emp_category')
            ->orWhereNotIn('emp_category', LeaveCreditService::COS_CATEGORIES));
    }
}
