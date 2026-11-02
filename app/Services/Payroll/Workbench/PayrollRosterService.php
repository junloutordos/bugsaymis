<?php

namespace App\Services\Payroll\Workbench;

use App\Models\HR\EmployeeProfile;
use App\Models\HR\ServiceRecordEntry;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Who is on a payroll period.
 *
 * Plantilla employees only. Start date = employee_profiles.appointment_date, else
 * users.hired_year/hired_month (1st of that month), else treated as already employed.
 * End date = a Service Record separation_date (users has no separation column). Inactive
 * users are on the roster only when a separation date falls inside the month.
 * Proration is on working days (Mon–Fri) — see PayrollRules::workingDays.
 */
class PayrollRosterService
{
    /**
     * @return Collection<int, array{user: User, section: string, days_employed: int, days_in_month: int, start: Carbon, end: Carbon}>
     */
    public function forMonth(int $year, int $month): Collection
    {
        $from = Carbon::create($year, $month, 1)->startOfDay();
        $to   = $from->copy()->endOfMonth()->startOfDay();
        $daysInMonth = PayrollRules::workingDays($from, $to);

        $users = User::whereIn('emp_category', SalaryBasisService::PLANTILLA)->get();
        $ids   = $users->pluck('id');

        $appointed = EmployeeProfile::whereIn('user_id', $ids)->whereNotNull('appointment_date')->pluck('appointment_date', 'user_id');
        $separated = ServiceRecordEntry::whereIn('user_id', $ids)->whereNotNull('separation_date')
            ->orderBy('separation_date')->get(['user_id', 'separation_date'])
            ->groupBy('user_id')->map(fn ($g) => $g->map(fn ($e) => Carbon::parse($e->separation_date)->startOfDay())->values());

        $rows = collect();
        foreach ($users as $u) {
            if ($appointed->has($u->id)) {
                $start = Carbon::parse($appointed->get($u->id))->startOfDay();
            } elseif ($u->hired_year && $u->hired_month) {
                $start = Carbon::create((int) $u->hired_year, (int) $u->hired_month, 1)->startOfDay();
            } else {
                $start = $from->copy();
            }
            if ($start->gt($to)) {
                continue;
            }

            // Only a separation AFTER the current start counts — an old one from before a re-appointment is history.
            $end = ($separated->get($u->id) ?? collect())->filter(fn (Carbon $d) => $d->gt($start))->last();
            if ($u->status === 'inactive' && ! ($end && $end->betweenIncluded($from, $to))) {
                continue;
            }
            if ($end && $end->lt($from)) {
                continue;
            }

            $effStart = $start->gt($from) ? $start : $from;
            $effEnd   = ($end && $end->lt($to)) ? $end : $to;

            $rows->push([
                'user'          => $u,
                'section'       => $u->emp_category === 'Plantilla Non-Teaching' ? 'STAFF' : 'FACULTY',
                'days_employed' => PayrollRules::workingDays($effStart, $effEnd),
                'days_in_month' => $daysInMonth,
                'start'         => $effStart,
                'end'           => $effEnd,
            ]);
        }

        return $rows
            ->sortBy([fn ($a, $b) => ($a['section'] === 'STAFF' ? 0 : 1) <=> ($b['section'] === 'STAFF' ? 0 : 1),
                      fn ($a, $b) => strcasecmp($a['user']->name, $b['user']->name)])
            ->values();
    }
}
