<?php

namespace App\Services\Payroll\Workbench;

use App\Models\HR\DtrRecord;
use App\Models\HR\LeaveTardinessDeduction;
use App\Models\User;
use Carbon\Carbon;

/**
 * Pre-compute checks for payroll month M against the previous month's attendance.
 * Computing is still allowed when a gate fails — the caller must then supply an
 * override reason (see PayrollWorkbenchController::compute).
 */
class PayrollGateService
{
    public function __construct(private PayrollFeedService $feed)
    {
    }

    /** @return array{ok: bool, issues: array<int, array{code: string, message: string, count: int}>} */
    public function check(int $year, int $month): array
    {
        [$ay, $am] = $this->feed->attendanceMonth($year, $month);
        $from = Carbon::create($ay, $am, 1)->startOfDay()->toDateString();
        $to   = Carbon::create($ay, $am, 1)->endOfMonth()->toDateString();

        $plantilla = User::whereIn('emp_category', SalaryBasisService::PLANTILLA)->where('status', '<>', 'inactive')->pluck('id');
        $label     = Carbon::create($ay, $am, 1)->format('F Y');
        $issues    = [];

        $unlocked = DtrRecord::whereIn('user_id', $plantilla)->whereBetween('work_date', [$from, $to])->where('is_locked', false)->count();
        if ($unlocked > 0) {
            $issues[] = ['code' => 'dtr_unlocked', 'count' => $unlocked,
                'message' => "{$unlocked} DTR day(s) in {$label} are not locked yet."];
        }

        $withMinutes = DtrRecord::whereIn('user_id', $plantilla)->whereBetween('work_date', [$from, $to])
            ->whereRaw('(late_minutes + undertime_minutes) > 0')->distinct()->pluck('user_id');
        $posted = LeaveTardinessDeduction::where('year', $ay)->where('month', $am)->where('status', 'posted')
            ->whereIn('user_id', $withMinutes)->distinct()->pluck('user_id');
        $unposted = $withMinutes->diff($posted)->count();
        if ($unposted > 0) {
            $issues[] = ['code' => 'lates_unposted', 'count' => $unposted,
                'message' => "{$unposted} employee(s) have lates/undertime in {$label} that HR has not posted."];
        }

        return ['ok' => $issues === [], 'issues' => $issues];
    }
}
