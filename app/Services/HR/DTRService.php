<?php

namespace App\Services\HR;

use App\Models\GatePass;
use App\Models\HR\BiometricLog;
use App\Models\HR\DtrRecord;
use App\Models\HR\EmployeeSchedule;
use App\Models\HR\Holiday;
use App\Models\HR\LeaveApplication;
use App\Models\HR\OnlineTimePunch;
use App\Models\User;
use App\Models\WFHAttendance;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class DTRService
{
    /**
     * Day types for which the whole day is excused (holiday, work suspension, or a partial
     * holiday that covers the entire working day): late/undertime are not measured.
     */
    private const EXCUSED_DAY_TYPES = ['holiday_regular', 'holiday_special', 'rest_day_holiday'];

    /**
     * Generate or update DTR records for a user over a date range
     * by processing their resolved biometric logs.
     */
    public function generate(int $userId, string $dateFrom, string $dateTo): void
    {
        $from = Carbon::parse($dateFrom);
        $to   = Carbon::parse($dateTo);

        // For overnight shifts, we need logs from the day AFTER $to as well
        // (the time-out punch of the last overnight shift lands on $to+1)
        $logQueryTo = $to->copy()->addDay()->endOfDay();

        $allLogs = BiometricLog::where('user_id', $userId)
            ->where('is_resolved', true)
            ->where('is_duplicate', false)
            ->whereBetween('log_datetime', [
                $from->startOfDay()->format('Y-m-d H:i:s'),
                $logQueryTo->format('Y-m-d H:i:s'),
            ])
            ->orderBy('log_datetime')
            ->get();
        // Do NOT group by date yet — we'll do shift-aware grouping per date below

        // Effective holiday per date for this employee's category (yearly repeats,
        // audience and partial-day coverage resolved)
        $user      = User::find($userId);
        $holidays  = (new HolidayCalendar())->forRange($dateFrom, $dateTo, $user?->emp_category);

        // Load WFH attendances for this range keyed by date
        $wfhAttendances = WFHAttendance::where('user_id', $userId)
            ->whereBetween('date', [$dateFrom, $dateTo])
            ->get()
            ->keyBy(fn ($w) => Carbon::parse($w->date)->toDateString());

        // Load verified Online Time Punches for this range, grouped by date
        $onlinePunches = OnlineTimePunch::where('user_id', $userId)
            ->where('match_status', 'verified')
            ->whereBetween('work_date', [$dateFrom, $dateTo])
            ->get()
            ->groupBy(fn ($p) => Carbon::parse($p->work_date)->toDateString());

        // Load approved leave applications overlapping the range
        $leaves = LeaveApplication::where('user_id', $userId)
            ->where('status', 'approved')
            ->where('date_from', '<=', $dateTo)
            ->where('date_to', '>=', $dateFrom)
            ->get();

        // Study-leave periods (Full-time plots the day; Partial only excuses days the employee tagged)
        $studyPeriods = app(StudyLeaveService::class)->periodsOverlapping($userId, $dateFrom, $dateTo);

        // COS employees may generate one advance day ahead for cut-off processing
        $isCos     = in_array($user?->emp_category ?? '', ['COS Teaching', 'COS Non Teaching']);
        $tomorrow  = now()->addDay()->startOfDay();

        // Approved gate passes with recorded actual times, grouped by date —
        // derived live from the gatepass table so the deduction self-heals on
        // every regeneration instead of being a one-time subtraction.
        $gatepassPasses = $this->gatepassPassesByDate($user?->badge_id, $dateFrom, $dateTo);

        // Iterate each calendar date in the range
        for ($date = $from->copy(); $date->lte($to); $date->addDay()) {
            $dateStr   = $date->toDateString();
            $isAdvance = $date->isFuture() && $isCos && $date->lte($tomorrow);

            // Skip future dates; COS employees may generate one advance day (cut-off)
            if ($date->isFuture() && ! $isAdvance) {
                continue;
            }

            // Check if locked, or manually protected — an admin-corrected
            // record (edit() sets time_manually_edited; the WFH-override edit
            // sets wfh_overridden) must not be silently reverted by the next
            // resync of the raw punch sources.
            $existing = DtrRecord::where('user_id', $userId)->where('work_date', $dateStr)->first();
            if ($existing && ($existing->is_locked || $existing->wfh_overridden || $existing->time_manually_edited)) {
                continue;
            }

            // Fetch the active schedule for this date
            $schedule = EmployeeSchedule::where('user_id', $userId)
                ->activeOnDate($dateStr)
                ->orderByDesc('effective_date')
                ->first();

            if (! $schedule) {
                $schedule = EmployeeSchedule::where('user_id', $userId)
                    ->where('is_default', true)
                    ->first();
            }

            // Determine day type
            [$dayType, $isWorkDay] = $this->getDayType($dateStr, $date, $schedule, $holidays);

            // A half-day / time-range holiday keeps the day "regular" but shrinks what
            // is expected of the employee; $holidayAdj carries the adjusted boundaries.
            $holiday    = $holidays->get($dateStr);
            $holidayAdj = ($dayType === 'regular' && $holiday?->excusesWork() && $holiday->isPartial())
                ? $this->holidayAdjustment($holiday, $dateStr, $schedule)
                : null;

            // Rest days (weekend / scheduled off-day) are skipped UNLESS the
            // employee actually has biometric punches that day — e.g. COS or
            // Plantilla staff who rendered weekend overtime. In that case we
            // still generate the record so the punches show up on the DTR,
            // but there is no scheduled time to compare against, so late /
            // undertime / overtime are not computed (see below).
            $logsForDay   = $this->getLogsForShift($allLogs, $dateStr, $schedule);
            $onlineForDay = $onlinePunches->get($dateStr, collect());
            $hasPunches   = $logsForDay->isNotEmpty() || $onlineForDay->isNotEmpty();
            if ($dayType === 'rest_day' && ! $hasPunches) {
                continue;
            }
            $isWorkedRestDay = $dayType === 'rest_day' && $hasPunches;

            // Find approved leave covering this date
            $leave = $leaves->first(fn ($l) => $l->coversDate($dateStr));

            $studyExcused = ! $leave && (
                $studyPeriods->contains(fn ($p) => $p->type === 'full' && $p->covers($dateStr))
                || ($existing?->is_study_partial
                    && $studyPeriods->contains(fn ($p) => $p->type === 'partial' && $p->covers($dateStr)))
            );

            $hasOnlinePunch = $onlineForDay->isNotEmpty();

            // Merge physical and verified online punches. Online punches are
            // explicit slot anchors, while physical logs fill the other slots
            // using the existing chronological parsing rules.
            [$timeInAm, $timeOutAm, $timeInPm, $timeOutPm] = $this->mergePunches(
                $logsForDay,
                $onlineForDay,
                $dateStr,
                $schedule
            );

            // WFH fallback: when there are no biometric logs or online punches
            // for this date but the employee has a WFH attendance record, map
            // all four WFH slots onto the DTR time columns so hours &
            // late/undertime compute correctly.
            //   time_in   → time_in_am  (morning arrival)
            //   break_out → time_out_am (lunch departure)
            //   break_in  → time_in_pm  (return from lunch)
            //   time_out  → time_out_pm (end of day)
            $wfh = $wfhAttendances->get($dateStr);
            if ($wfh && $logsForDay->isEmpty() && ! $hasOnlinePunch) {
                $timeInAm  = $wfh->time_in   ? Carbon::parse($wfh->time_in)->format('H:i:s')   : null;
                $timeOutAm = $wfh->break_out  ? Carbon::parse($wfh->break_out)->format('H:i:s') : null;
                $timeInPm  = $wfh->break_in   ? Carbon::parse($wfh->break_in)->format('H:i:s')  : null;
                $timeOutPm = $wfh->time_out   ? Carbon::parse($wfh->time_out)->format('H:i:s')  : null;
            }

            $usedWfh    = $wfh && $logsForDay->isEmpty() && ! $hasOnlinePunch;
            $source     = match (true) {
                $logsForDay->isNotEmpty() => 'biometric',
                $hasOnlinePunch            => 'online_punch',
                $usedWfh                   => 'wfh',
                default                    => null,
            };

            // Compute metrics
            $isOvernight      = $schedule && $schedule->isOvernightShift($dateStr);
            $lunchDuration    = $this->getLunchDurationMinutes($dateStr, $schedule);
            $hoursWorked      = $this->computeHoursWorked($timeInAm, $timeOutAm, $timeInPm, $timeOutPm, $isOvernight, $lunchDuration, $holidayAdj);
            $hasAnyPunchTime = $timeInAm || $timeOutAm || $timeInPm || $timeOutPm;
            $isRestDayWork   = $isWorkedRestDay
                || (in_array($dayType, self::EXCUSED_DAY_TYPES, true) && $hasAnyPunchTime);
            if ($isWorkedRestDay) {
                // No scheduled time-in/out exists for a rest day — punches are
                // reflected as-is, with no late/undertime comparison against a
                // weekday schedule. Overtime follows the category rule below.
                $lateMinutes      = 0.0;
                $undertimeMinutes = 0.0;
                $overtimeMinutes  = 0.0;
            } else {
                // On a whole-day holiday or work suspension nothing is scheduled, so an employee
                // who reports anyway is not measured for late/undertime; their punches and hours
                // are still recorded.
                $excusedDay       = in_array($dayType, self::EXCUSED_DAY_TYPES, true);
                $lateMinutes      = $excusedDay ? 0.0 : $this->computeLateMinutes($timeInAm, $timeInPm, $dateStr, $schedule, $holidayAdj);
                $undertimeMinutes = $excusedDay ? 0.0 : $this->computeUndertimeMinutes($timeOutAm, $timeOutPm, $dateStr, $schedule, $holidayAdj);
                $overtimeMinutes  = $this->computeOvertimeMinutes($timeOutPm, $dateStr, $schedule);
            }

            if ($isRestDayWork) {
                $overtimeMinutes = $this->restDayWorkOvertime($user?->emp_category, $hoursWorked);
            }

            // Study leave excuses the day: no late/undertime is measured against the schedule.
            if ($studyExcused) {
                $lateMinutes      = 0.0;
                $undertimeMinutes = 0.0;
            }

            // Determine attendance status.
            // WFH days (no biometric logs, no online punch, WFH attendance present)
            // get their own status so they are never counted as absent.
            // Online Punch days are treated like ordinary presence — the
            // employee was physically present and verified via face match,
            // so the normal present/half_day/absent logic applies.
            // Official-travel days (is_travel, set via penned entry) with no
            // actual punches stay neutral pending the employee's penned entry
            // instead of being marked absent — is_travel survives across
            // updateOrCreate() below since it is never in the update payload.
            $hasAnyTimeData = $timeInAm || $timeOutAm || $timeInPm || $timeOutPm;
            if ($usedWfh && ! $leave) {
                $attendanceStatus = 'wfh';
            } elseif ($existing?->is_travel && ! $leave && ! $hasAnyTimeData) {
                $attendanceStatus = 'on_official_business';
            } elseif ($studyExcused && ! $hasAnyTimeData && ! in_array($dayType, self::EXCUSED_DAY_TYPES, true)) {
                $attendanceStatus = 'on_study_leave';
            } else {
                $presenceLogs     = $logsForDay->isNotEmpty() ? $logsForDay : $onlineForDay;
                $attendanceStatus = $this->getAttendanceStatus(
                    $presenceLogs,
                    $leave,
                    $dayType,
                    $hoursWorked,
                    $lateMinutes,
                    $schedule,
                    $timeInAm,
                    $timeOutPm,
                    $holidayAdj,
                    [$timeInAm, $timeOutAm, $timeInPm, $timeOutPm]
                );
            }

            // Apply approved gate-pass time deductions after attendance status is
            // determined from raw punches — the deduction adjusts hours/undertime
            // only, it never flips present/half_day/absent.
            $gpDeduction = $this->gatepassDeduction(
                $gatepassPasses[$dateStr] ?? [], $dateStr, $schedule, [$timeInAm, $timeOutAm, $timeInPm, $timeOutPm]
            );
            if ($gpDeduction['total'] > 0 || $gpDeduction['undertime'] > 0) {
                $hoursWorked       = max(0, $hoursWorked - round($gpDeduction['total'] / 60, 2));
                $undertimeMinutes += $gpDeduction['undertime'];
            }

            DtrRecord::updateOrCreate(
                ['user_id' => $userId, 'work_date' => $dateStr],
                [
                    'schedule_id'          => $schedule?->id,
                    'time_in_am'           => $timeInAm,
                    'time_out_am'          => $timeOutAm,
                    'time_in_pm'           => $timeInPm,
                    'time_out_pm'          => $timeOutPm,
                    'hours_worked'         => round($hoursWorked, 2),
                    'late_minutes'         => round($lateMinutes, 2),
                    'undertime_minutes'    => round($undertimeMinutes, 2),
                    'overtime_minutes'     => round($overtimeMinutes, 2),
                    'gatepass_deduction_minutes' => round($gpDeduction['total'], 2),
                    'gatepass_undertime_minutes' => round($gpDeduction['undertime'], 2),
                    // A worked rest day (weekend punches present) is stored as
                    // a regular day so it prints/displays actual time punches
                    // instead of the "SATURDAY"/"SUNDAY" rest-day placeholder.
                    'day_type'             => $isWorkedRestDay ? 'regular' : $dayType,
                    'is_rest_day_work'     => $isRestDayWork,
                    'holiday_id'           => $holiday?->excusesWork() ? $holiday->id : null,
                    'attendance_status'    => $attendanceStatus,
                    'leave_application_id' => $leave?->id,
                    'wfh_attendance_id'    => $usedWfh ? $wfh->id : null,
                    'source'               => $source,
                    'is_advance'           => $isAdvance,
                    'processed_by'         => Auth::user() instanceof User ? Auth::id() : null,
                    'processed_at'         => now(),
                ]
            );
        }
    }

    /**
     * Human-friendly early/on-time/late/undertime/overtime summary for a single
     * punch, for immediate employee-facing feedback. Unlike generate()'s
     * late_minutes/undertime_minutes (cumulative day totals that floor early
     * arrivals to 0), this reports the early case too and is scoped to just
     * the one punch just submitted. Returns null when there's no schedule to
     * compare against or the DTR record hasn't been generated yet.
     */
    public function summaryForPunch(int $userId, string $date, string $punchType): ?array
    {
        $schedule = EmployeeSchedule::where('user_id', $userId)
            ->activeOnDate($date)
            ->orderByDesc('effective_date')
            ->first();

        if (! $schedule) {
            $schedule = EmployeeSchedule::where('user_id', $userId)
                ->where('is_default', true)
                ->first();
        }

        if (! $schedule) {
            return null;
        }

        $record = DtrRecord::where('user_id', $userId)->where('work_date', $date)->first();

        $actualTime = match ($punchType) {
            'time_in_am'  => $record?->time_in_am,
            'time_out_am' => $record?->time_out_am,
            'time_in_pm'  => $record?->time_in_pm,
            'time_out_pm' => $record?->time_out_pm,
            default       => null,
        };

        if (! $actualTime) {
            return null;
        }

        $actual       = Carbon::parse($date . ' ' . $this->floorToMinute($actualTime));
        $breakMinutes = $this->getBreakMinutes($date, $schedule);
        $grace        = max(0, (int) ($schedule->grace_period_minutes ?? 15));

        // Half-day / time-range holiday: judge the punch against the shortened day.
        $holiday = (new HolidayCalendar())->forDate($date, User::whereKey($userId)->value('emp_category'));
        $adj     = ($holiday?->excusesWork() && $holiday->isPartial())
            ? $this->holidayAdjustment($holiday, $date, $schedule)
            : null;
        if ($holiday?->excusesWork() && ($holiday->isPartial() === false || ($adj['fully'] ?? false))) {
            return null;   // whole day excused: no arrival/departure feedback against a schedule
        }
        if ($adj !== null && ! $adj['fully']) {
            $partial = $this->partialPunchSummary($punchType, $actual, $date, $adj, $grace);
            if ($partial !== false) {
                return $partial;
            }
        }

        return match ($punchType) {
            'time_in_am' => $this->arrivalSummary(
                $actual,
                $schedule->getTimeIn($date) ? Carbon::parse($date . ' ' . $schedule->getTimeIn($date)) : null,
                $grace
            ),
            'time_in_pm' => $this->arrivalSummary(
                $actual,
                $this->lunchEnd($date, $schedule)
                    ? Carbon::parse($date . ' ' . $this->lunchEnd($date, $schedule))
                    : Carbon::parse($date)->startOfDay()->addMinutes($breakMinutes + 30),
                0 // no grace on returning from lunch
            ),
            'time_out_am' => $this->departureSummary(
                $actual,
                $this->lunchStart($date, $schedule)
                    ? Carbon::parse($date . ' ' . $this->lunchStart($date, $schedule))
                    : Carbon::parse($date)->startOfDay()->addMinutes($breakMinutes - 30)
            ),
            'time_out_pm' => $this->departureSummary(
                $this->actualTimeOutPm($date, $actual, $schedule),
                $this->scheduledTimeOut($date, $schedule)
            ),
            default => null,
        };
    }

    /**
     * Punch feedback on a half-day / time-range holiday. Returns false when the holiday
     * does not change how this particular punch is judged (caller falls back to the
     * regular schedule), null when no summary applies (that slot is not expected).
     *
     * @param  array<string, mixed>  $adj  see holidayAdjustment()
     * @return array<string, mixed>|null|false
     */
    private function partialPunchSummary(string $punchType, Carbon $actual, string $date, array $adj, int $grace): array|null|false
    {
        $at             = fn (int $min) => Carbon::parse($date)->startOfDay()->addMinutes($min);
        $head           = $adj['in'] !== null;
        $tail           = $adj['out'] !== null;
        $afternoonStart = $head && $adj['in'] >= $adj['lunch_end'];
        $morningOnly    = $tail && $adj['out'] <= $adj['lunch_start'];

        // Leaving later than a shortened day's end is not "overtime" here; the DTR
        // only counts overtime past the real schedule.
        $leave = function (Carbon $expected) use ($actual) {
            $s = $this->departureSummary($actual, $expected);

            return ($s && $s['status'] === 'overtime') ? ['status' => 'on_time', 'minutes' => 0] : $s;
        };

        return match ($punchType) {
            'time_in_am'  => $afternoonStart ? null : ($head ? $this->arrivalSummary($actual, $at($adj['in']), $grace) : false),
            'time_in_pm'  => $afternoonStart ? $this->arrivalSummary($actual, $at($adj['in']), 0) : ($morningOnly ? null : false),
            'time_out_am' => $afternoonStart ? null : ($morningOnly ? $leave($at($adj['out'])) : false),
            'time_out_pm' => $tail ? $leave($at($adj['out'])) : false,
            default       => false,
        };
    }

    private function scheduledTimeOut(string $date, EmployeeSchedule $schedule): ?Carbon
    {
        $timeOut = $schedule->getTimeOut($date);
        if (! $timeOut) {
            return null;
        }

        $scheduled = Carbon::parse($date . ' ' . $timeOut);
        if ($schedule->isOvernightShift($date)) {
            $scheduled->addDay();
        }

        return $scheduled;
    }

    /**
     * time_out_pm is stored as a TIME column against the shift's start
     * work_date even for overnight shifts, where the actual departure is
     * really early-morning hours of the NEXT calendar day — mirrors the same
     * adjustment in computeOvertimeMinutes()/computeUndertimeMinutes().
     */
    private function actualTimeOutPm(string $date, Carbon $actual, EmployeeSchedule $schedule): Carbon
    {
        if ($schedule->isOvernightShift($date) && $actual->lt(Carbon::parse($date . ' 12:00:00'))) {
            return $actual->copy()->addDay();
        }

        return $actual;
    }

    private function arrivalSummary(Carbon $actual, ?Carbon $scheduled, int $graceMinutes): ?array
    {
        if (! $scheduled) {
            return null;
        }

        $diffMinutes = (int) round(($actual->getTimestamp() - $scheduled->getTimestamp()) / 60);

        if ($diffMinutes < 0) {
            return ['status' => 'early', 'minutes' => abs($diffMinutes)];
        }
        if ($diffMinutes <= $graceMinutes) {
            return ['status' => 'on_time', 'minutes' => 0];
        }
        return ['status' => 'late', 'minutes' => $diffMinutes];
    }

    private function departureSummary(Carbon $actual, ?Carbon $scheduled): ?array
    {
        if (! $scheduled) {
            return null;
        }

        $diffMinutes = (int) round(($actual->getTimestamp() - $scheduled->getTimestamp()) / 60);

        if ($diffMinutes < 0) {
            return ['status' => 'undertime', 'minutes' => abs($diffMinutes)];
        }
        if ($diffMinutes > 0) {
            return ['status' => 'overtime', 'minutes' => $diffMinutes];
        }
        return ['status' => 'on_time', 'minutes' => 0];
    }

    /**
     * Re-apply gate pass deductions to the employee's DTR record for the given date.
     * Called when actual_timeout/actual_timein are recorded or corrected on an
     * approved gate pass. Delegates to recompute(), which derives the deduction
     * live from the gatepass table — safe to call repeatedly.
     */
    public function applyGatepassToDate(int $userId, string $date): void
    {
        $record = DtrRecord::where('user_id', $userId)
            ->where('work_date', $date)
            ->where('is_locked', false)
            ->first();

        if (! $record) {
            return;
        }

        $this->recompute($record);
    }

    /**
     * Finally approved gate passes with a recorded time out (see GatePass for the
     * rules), per date, for one employee's badge within [$dateFrom, $dateTo]. Queried live
     * from the gatepass table on every call (generate/recompute) so the
     * deduction self-heals instead of being a one-time subtraction.
     *
     * @return array<string, list<array{out: int, in: int, undertime: bool, exempt: bool, current: bool}>> minutes from midnight
     */
    private function gatepassPassesByDate(?string $badgeId, string $dateFrom, string $dateTo): array
    {
        if (! $badgeId) {
            return [];
        }

        $rows = DB::table('gatepass')
            ->whereRaw('CAST(badgeNumber AS CHAR) = ?', [(string) $badgeId])
            ->whereIn('status', GatePass::FINAL_STATUSES)
            ->get();

        return $this->groupGatepassRows($rows, $dateFrom, $dateTo)[(string) $badgeId] ?? [];
    }

    /**
     * Same as gatepassPassesByDate() for many badges in one query — used by
     * the Hazard Report so the roster doesn't run one gatepass query per
     * employee.
     *
     * @param  string[]  $badgeIds
     * @return array<string, array<string, list<array{out: int, in: int, undertime: bool}>>> keyed by badge, then date
     */
    public function gatepassPassesForBadges(array $badgeIds, string $dateFrom, string $dateTo): array
    {
        $numeric = array_values(array_filter($badgeIds, fn ($b) => ctype_digit((string) $b)));
        if (! $numeric) {
            return [];
        }

        $rows = DB::table('gatepass')
            ->whereIn('badgeNumber', $numeric)
            ->whereIn('status', GatePass::FINAL_STATUSES)
            ->get();

        return $this->groupGatepassRows($rows, $dateFrom, $dateTo);
    }

    private function groupGatepassRows(Collection $rows, string $dateFrom, string $dateTo): array
    {
        $result = [];
        foreach ($rows as $gp) {
            $out = trim($gp->actual_timeout ?? '');
            if ($out === '') {
                continue;
            }

            try {
                $dateStr = Carbon::parse($gp->gatepass_date)->toDateString();
                $in      = GatePass::effectiveTimeIn($gp, $dateStr);
                if ($in === null) {
                    continue;
                }
                $outAt = Carbon::parse($out);
                $inAt  = Carbon::parse($in);
            } catch (\Throwable) {
                continue;
            }
            if ($dateStr < $dateFrom || $dateStr > $dateTo || ! GatePass::deductsFromDtr($gp->status, $dateStr)) {
                continue;
            }

            $outMin = $outAt->hour * 60 + $outAt->minute;
            $inMin  = $inAt->hour * 60 + $inAt->minute;
            if ($inMin <= $outMin) {
                continue;
            }

            $type    = strtolower(trim($gp->gatepass_type ?? ''));
            $current = $dateStr >= GatePass::APPROVED_DEDUCTS_FROM;

            $result[(string) $gp->badgeNumber][$dateStr][] = [
                'out'       => $outMin,
                'in'        => $inMin,
                // Undertime is filed as a Personal pass; before the cut-over only a literal 'Undertime' type counted.
                'undertime' => $current ? in_array($type, ['personal', 'undertime'], true) : $type === 'undertime',
                'exempt'    => $current && in_array($type, GatePass::OFFICIAL_TYPES, true),
                'current'   => $current,
            ];
        }

        foreach ($result as &$byDate) {
            foreach ($byDate as &$passes) {
                usort($passes, fn ($a, $b) => $a['out'] <=> $b['out']);
            }
        }

        return $result;
    }

    /**
     * Minutes a day's gate passes take off the DTR. Only the part of a pass
     * inside the official time counts, and the lunch break inside a pass is
     * not charged — lunch is already unpaid, so a 09:28–13:36 pass over a
     * 12:00–13:00 lunch costs 3h 08m, not 4h 08m. Overnight shifts have no
     * official window or lunch to clip against, so the full pass is charged.
     *
     * From the cut-over (GatePass::APPROVED_DEDUCTS_FROM) nothing is charged twice:
     * hours lose only the part of a pass inside the punched presence, and undertime
     * skips what the punches already count as late or early. Official trips are free.
     *
     * @param  list<array{out: int, in: int, undertime: bool, exempt: bool, current: bool}>  $passes
     * @param  array{0: ?string, 1: ?string, 2: ?string, 3: ?string}  $punches  AM in/out, PM in/out
     * @return array{total: int, undertime: int}
     */
    private function gatepassDeduction(array $passes, string $dateStr, ?EmployeeSchedule $schedule, array $punches): array
    {
        $result = ['total' => 0, 'undertime' => 0];
        if (! $passes) {
            return $result;
        }

        $overnight = $schedule && $schedule->isOvernightShift($dateStr);
        $official  = $overnight ? null : $this->officialWindowMinutes($dateStr, $schedule);
        $lunch     = $overnight ? null : $this->lunchWindowMinutes($dateStr, $schedule);

        $presence = $overnight ? null : $this->presenceRanges($punches, $dateStr, $schedule);
        $counted  = $this->punchShortfalls($punches, $official, $lunch);

        foreach ($passes as $pass) {
            if ($pass['exempt']) {
                continue;
            }

            $segments = [[$pass['out'], $pass['in']]];
            if ($official) {
                $segments = $this->intersectIntervals($segments, $official[0], $official[1]);
            }
            if ($lunch) {
                $segments = $this->subtractInterval($segments, $lunch[0], $lunch[1]);
            }

            $charged = $segments;
            if ($pass['current'] && ! $overnight) {
                $charged = [];
                foreach ($presence ?? [] as [$from, $to]) {
                    array_push($charged, ...$this->intersectIntervals($segments, $from, $to));
                }
            }
            $result['total'] += $this->sumIntervals($charged);

            if ($pass['undertime']) {
                $uncounted = $segments;
                if ($pass['current']) {
                    foreach ($counted as [$from, $to]) {
                        $uncounted = $this->subtractInterval($uncounted, $from, $to);
                    }
                }
                $result['undertime'] += $this->sumIntervals($uncounted);
            }
        }

        return $result;
    }

    /**
     * Time physically in campus for one DTR day, the basis of Hazard Actual
     * Exposure: punches clipped to the official time (early arrival and
     * overtime don't count), minus lunch, minus the time actually outside on
     * a gate pass, capped at 8 hours.
     *
     * Returns minutes = null when the punches can't form a session (e.g. a
     * lone time-in) — the caller decides what that means.
     *
     * @param  list<array{out: int, in: int, undertime: bool}>  $passes
     * @return array{minutes: ?int, official: ?array{0: int, 1: int}}
     */
    public function inCampusBreakdown(DtrRecord $record, array $passes, bool $verifiedOnly = false): array
    {
        $date     = Carbon::parse($record->work_date)->toDateString();
        $schedule = $record->schedule ?: $this->resolveSchedule($record->user_id, $date);

        $pick = fn (string $slot) => $verifiedOnly
            ? $record->{$slot}
            : ($record->{$slot} ?? $record->{'penned_'.$slot});
        [$inAm, $outAm, $inPm, $outPm] = array_map($pick, ['time_in_am', 'time_out_am', 'time_in_pm', 'time_out_pm']);

        $cap = self::IN_CAMPUS_CAP_MINUTES;

        if ($schedule && $schedule->isOvernightShift($date)) {
            $worked = (int) round($this->computeHoursWorked($inAm, $outAm, $inPm, $outPm, true, 0) * 60);
            if ($worked <= 0) {
                return ['minutes' => null, 'official' => null];
            }
            $outside = array_sum(array_map(fn ($p) => $p['in'] - $p['out'], $passes));

            return ['minutes' => min($cap, max(0, $worked - $outside)), 'official' => null];
        }

        $official = $this->officialWindowMinutes($date, $schedule);
        $presence = $this->presenceRanges([$inAm, $outAm, $inPm, $outPm], $date, $schedule);
        if ($presence === null) {
            return ['minutes' => null, 'official' => $official];
        }

        if ($official) {
            $presence = $this->intersectIntervals($presence, $official[0], $official[1]);
        }
        foreach ($passes as $pass) {
            $presence = $this->subtractInterval($presence, $pass['out'], $pass['in']);
        }

        return ['minutes' => min($cap, $this->sumIntervals($presence)), 'official' => $official];
    }

    /**
     * Same punch-pattern rules as computeHoursWorked(), as time ranges in minutes.
     * Null when the punches can't form a session (e.g. a lone time-in).
     *
     * @param  array{0: ?string, 1: ?string, 2: ?string, 3: ?string}  $punches
     * @return list<array{0: int, 1: int}>|null
     */
    private function presenceRanges(array $punches, string $date, ?EmployeeSchedule $schedule): ?array
    {
        [$a, $b, $c, $d] = array_map(fn (?string $t) => $t ? $this->timeStrToMinutes($t) : null, $punches);
        $lunch = $this->lunchWindowMinutes($date, $schedule);

        if ($a !== null && $b !== null && $c !== null && $d !== null) {
            return [[$a, $b], [$c, $d]];
        }
        if ($a !== null && $b !== null && $d !== null) {
            return [[$a, $b], [$b + $this->getLunchDurationMinutes($date, $schedule), $d]];
        }
        if ($a !== null && $d !== null) {
            return $lunch ? $this->subtractInterval([[$a, $d]], $lunch[0], $lunch[1]) : [[$a, $d]];
        }
        if ($a !== null && $b !== null) {
            return [[$a, $b]];
        }

        return $c !== null && $d !== null ? [[$c, $d]] : null;
    }

    /**
     * The stretches of the official day that late/undertime already charge from the punches:
     * arriving late (morning or after lunch) and leaving early (before lunch or at day's end).
     *
     * @return list<array{0: int, 1: int}>
     */
    private function punchShortfalls(array $punches, ?array $official, ?array $lunch): array
    {
        if (! $official) {
            return [];
        }

        [$a, $b, $c, $d] = array_map(fn (?string $t) => $t ? $this->timeStrToMinutes($t) : null, $punches);
        $gaps = [];
        if ($a !== null && $a > $official[0]) {
            $gaps[] = [$official[0], $a];
        }
        if ($d !== null && $d < $official[1]) {
            $gaps[] = [$d, $official[1]];
        }
        if ($lunch && $b !== null && $b < $lunch[0]) {
            $gaps[] = [$b, $lunch[0]];
        }
        if ($lunch && $c !== null && $c > $lunch[1]) {
            $gaps[] = [$lunch[1], $c];
        }

        return $gaps;
    }

    private function resolveSchedule(int $userId, string $date): ?EmployeeSchedule
    {
        $key = $userId.'|'.$date;
        if (array_key_exists($key, $this->scheduleCache)) {
            return $this->scheduleCache[$key];
        }

        $schedule = EmployeeSchedule::where('user_id', $userId)
            ->activeOnDate($date)
            ->orderByDesc('effective_date')
            ->first()
            ?? EmployeeSchedule::where('user_id', $userId)->where('is_default', true)->first();

        return $this->scheduleCache[$key] = $schedule;
    }

    /** @return array{0: int, 1: int}|null official [time-in, time-out] in minutes from midnight */
    private function officialWindowMinutes(string $dateStr, ?EmployeeSchedule $schedule): ?array
    {
        $in  = $schedule?->getTimeIn($dateStr);
        $out = $schedule?->getTimeOut($dateStr);
        if (! $in || ! $out) {
            return null;
        }

        $window = [$this->timeStrToMinutes($in), $this->timeStrToMinutes($out)];

        return $window[1] > $window[0] ? $window : null;
    }

    /**
     * Lunch break [start, end] in minutes: the approved window when there is
     * one, else one hour around the noon-break midpoint (the same default the
     * hours-worked computation assumes).
     *
     * @return array{0: int, 1: int}
     */
    private function lunchWindowMinutes(string $dateStr, ?EmployeeSchedule $schedule): array
    {
        $window = $this->lunchWindow($dateStr, $schedule);
        if ($window) {
            return [$this->timeStrToMinutes($window[0]), $this->timeStrToMinutes($window[1])];
        }

        $mid = $this->getBreakMinutes($dateStr, $schedule);

        return [$mid - 30, $mid + 30];
    }

    /** @param list<array{0: int, 1: int}> $intervals */
    private function intersectIntervals(array $intervals, int $from, int $to): array
    {
        $out = [];
        foreach ($intervals as [$s, $e]) {
            $s = max($s, $from);
            $e = min($e, $to);
            if ($e > $s) {
                $out[] = [$s, $e];
            }
        }

        return $out;
    }

    /** @param list<array{0: int, 1: int}> $intervals */
    private function subtractInterval(array $intervals, int $from, int $to): array
    {
        $out = [];
        foreach ($intervals as [$s, $e]) {
            if ($to <= $s || $from >= $e) {
                $out[] = [$s, $e];

                continue;
            }
            if ($from > $s) {
                $out[] = [$s, $from];
            }
            if ($to < $e) {
                $out[] = [$to, $e];
            }
        }

        return $out;
    }

    /** @param list<array{0: int, 1: int}> $intervals */
    private function sumIntervals(array $intervals): int
    {
        return array_sum(array_map(fn ($i) => max(0, $i[1] - $i[0]), $intervals));
    }

    /**
     * When a leave application is finally approved, update any existing (unlocked)
     * DTR records within its date range to reflect on_leave status immediately —
     * without waiting for HR to re-run DTR generation.
     */
    public function applyLeaveToExistingDtrRecords(LeaveApplication $leave): void
    {
        DtrRecord::where('user_id', $leave->user_id)
            ->whereIn('work_date', $leave->leaveDates())
            ->update([
                'attendance_status'    => 'on_leave',
                'leave_application_id' => $leave->id,
            ]);
    }

    /**
     * Undo applyLeaveToExistingDtrRecords() for dates dropped from a leave (or for a whole cancelled
     * leave): clear the leave link and re-derive the day from the punches. Unlocked records are
     * regenerated; manually edited / WFH-overridden ones are recomputed from their stored times.
     * Locked records are left as they are (HR must unlock them first).
     *
     * @param  array<int, string>  $dates  Y-m-d
     * @return int  locked records that could not be released
     */
    public function releaseLeaveDates(LeaveApplication $leave, array $dates): int
    {
        if ($dates === []) {
            return 0;
        }

        $records = DtrRecord::where('user_id', $leave->user_id)
            ->where('leave_application_id', $leave->id)
            ->whereIn('work_date', $dates)
            ->get();

        $locked = 0;
        foreach ($records as $record) {
            if ($record->is_locked) {
                $locked++;
                continue;
            }

            // 'on_leave' is protected from recompute(), so drop the tag first.
            $record->update(['leave_application_id' => null, 'attendance_status' => 'absent']);

            $date = $record->work_date->toDateString();
            if ($record->time_manually_edited || $record->wfh_overridden) {
                $this->recompute($record->fresh());
            } else {
                $this->generate($record->user_id, $date, $date);
            }
        }

        return $locked;
    }

    /**
     * Recompute derived time metrics on an existing DTR record (after manual edit).
     */
    public function recompute(DtrRecord $record): void
    {
        $date     = $record->work_date->toDateString();
        $schedule = $record->schedule;

        // If no schedule is linked to this record, re-resolve the active schedule
        // for the employee on this date (covers records generated before a schedule
        // was assigned, or after a schedule change).
        if (! $schedule) {
            $schedule = EmployeeSchedule::where('user_id', $record->user_id)
                ->activeOnDate($date)
                ->orderByDesc('effective_date')
                ->first();

            if (! $schedule) {
                $schedule = EmployeeSchedule::where('user_id', $record->user_id)
                    ->where('is_default', true)
                    ->first();
            }

            if ($schedule) {
                $record->schedule_id = $schedule->id;
            }
        }

        // Biometric value takes precedence; penned entry fills any null slot.
        $timeInAm  = $record->time_in_am  ?? $record->penned_time_in_am;
        $timeOutAm = $record->time_out_am ?? $record->penned_time_out_am;
        $timeInPm  = $record->time_in_pm  ?? $record->penned_time_in_pm;
        $timeOutPm = $record->time_out_pm ?? $record->penned_time_out_pm;

        $isOvernight      = $schedule && $schedule->isOvernightShift($date);
        $lunchDuration    = $this->getLunchDurationMinutes($date, $schedule);

        // Half-day / time-range holiday: shorten the expected day (a whole-day holiday
        // keeps its existing behavior).
        $holiday    = (new HolidayCalendar())->forDate(
            $date,
            ($record->user ?? User::find($record->user_id))?->emp_category
        );
        $holidayAdj = ($holiday?->excusesWork() && $holiday->isPartial())
            ? $this->holidayAdjustment($holiday, $date, $schedule)
            : null;
        if ($holidayAdj !== null && $holidayAdj['fully']) {
            $holidayAdj = null;
        }

        $hoursWorked      = $this->computeHoursWorked($timeInAm, $timeOutAm, $timeInPm, $timeOutPm, $isOvernight, $lunchDuration, $holidayAdj);

        // A day is only a scheduled work day if the schedule (or the Mon-Fri
        // default) actually covers it. Weekend/off-day punches (e.g. weekend
        // overtime) have no scheduled time to compare against, so late /
        // undertime / overtime stay at zero — same rule generate() applies.
        $isScheduledDay = $schedule ? $schedule->isWorkDay($date) : ! Carbon::parse($date)->isWeekend();
        $hasPunchTime   = $timeInAm || $timeOutAm || $timeInPm || $timeOutPm;
        $isRestDayWork  = $hasPunchTime
            && (! $isScheduledDay || in_array($record->day_type, self::EXCUSED_DAY_TYPES, true));
        if ($isScheduledDay) {
            // Same rule as generate(): a whole-day holiday/work suspension is not measured for late/undertime.
            $excusedDay       = in_array($record->day_type, self::EXCUSED_DAY_TYPES, true);
            $lateMinutes      = $excusedDay ? 0.0 : $this->computeLateMinutes($timeInAm, $timeInPm, $date, $schedule, $holidayAdj);
            $undertimeMinutes = $excusedDay ? 0.0 : $this->computeUndertimeMinutes($timeOutAm, $timeOutPm, $date, $schedule, $holidayAdj);
            $overtimeMinutes  = $this->computeOvertimeMinutes($timeOutPm, $date, $schedule);
        } else {
            $lateMinutes      = 0.0;
            $undertimeMinutes = 0.0;
            $overtimeMinutes  = 0.0;
        }

        if ($isRestDayWork) {
            $overtimeMinutes = $this->restDayWorkOvertime(
                ($record->user ?? User::find($record->user_id))?->emp_category,
                $hoursWorked
            );
        }

        // Study leave (Full-time in force, or a Partial day the employee tagged) excuses late/undertime.
        $studyExcused = $this->studyExcused($record->user_id, $date, (bool) $record->is_study_partial);
        if ($studyExcused) {
            $lateMinutes      = 0.0;
            $undertimeMinutes = 0.0;
        }

        // Re-derive attendance status unless it is a protected status that was
        // set during generation from a data source recompute() doesn't reload
        // (leave, holiday, wfh). on_official_business is intentionally NOT
        // protected — it must re-derive every call so that filling in a penned
        // entry on a travel day flips it to present/half_day once real times
        // exist, instead of staying frozen empty forever.
        $protectedStatuses = ['on_leave', 'holiday', 'wfh'];
        if (! in_array($record->attendance_status, $protectedStatuses)) {
            $hasAnyPunch = $timeInAm || $timeOutAm || $timeInPm || $timeOutPm;
            if (! $hasAnyPunch && $record->is_travel) {
                $attendanceStatus = 'on_official_business';
            } elseif (! $hasAnyPunch && $studyExcused) {
                $attendanceStatus = 'on_study_leave';
            } elseif (! $hasAnyPunch) {
                $attendanceStatus = 'absent';
            } elseif ($holidayAdj !== null) {
                $attendanceStatus = $this->partialDayStatus(
                    $holidayAdj, $timeInAm, $timeOutAm, $timeInPm, $timeOutPm, $hoursWorked, $lateMinutes, $schedule
                );
            } elseif ($timeInAm && $timeOutPm) {
                // CSC rule: AM arrival + PM departure = full day present
                $attendanceStatus = 'present';
            } elseif (
                $hoursWorked < ($schedule?->half_day_hours ?? 4) ||
                $lateMinutes >= ($schedule?->late_threshold_minutes ?? 240)
            ) {
                $attendanceStatus = 'half_day';
            } else {
                $attendanceStatus = 'present';
            }
        } else {
            $attendanceStatus = $record->attendance_status;
        }

        // Re-apply approved gate-pass time deductions, derived live from the
        // gatepass table — this is what makes the deduction survive a recompute
        // triggered by a penned-entry edit, schedule change, or biometric resync.
        $badgeId     = $record->user?->badge_id ?? User::find($record->user_id)?->badge_id;
        $gpDeduction = $this->gatepassDeduction(
            $this->gatepassPassesByDate($badgeId, $date, $date)[$date] ?? [], $date, $schedule, [$timeInAm, $timeOutAm, $timeInPm, $timeOutPm]
        );
        if ($gpDeduction['total'] > 0 || $gpDeduction['undertime'] > 0) {
            $hoursWorked       = max(0, $hoursWorked - round($gpDeduction['total'] / 60, 2));
            $undertimeMinutes += $gpDeduction['undertime'];
        }

        $record->update([
            'schedule_id'       => $record->schedule_id,
            'hours_worked'      => round($hoursWorked, 2),
            'late_minutes'      => round($lateMinutes, 2),
            'undertime_minutes' => round($undertimeMinutes, 2),
            'overtime_minutes'  => round($overtimeMinutes, 2),
            'is_rest_day_work'  => $isRestDayWork,
            'gatepass_deduction_minutes' => round($gpDeduction['total'], 2),
            'gatepass_undertime_minutes' => round($gpDeduction['undertime'], 2),
            'holiday_id'        => $holiday?->excusesWork() ? $holiday->id : null,
            'attendance_status' => $attendanceStatus,
        ]);
    }

    /**
     * Hours worked from biometric/online punches alone, ignoring any
     * self-declared ("penned") fallback — used by HazardReportService to
     * classify a day with unreviewed penned data without waiting on HR
     * review when the verified punches alone already clear the threshold.
     */
    public function computeVerifiedHoursWorked(DtrRecord $record): float
    {
        $date     = $record->work_date->toDateString();
        $schedule = $record->schedule;

        if (! $schedule) {
            $schedule = EmployeeSchedule::where('user_id', $record->user_id)
                ->activeOnDate($date)
                ->orderByDesc('effective_date')
                ->first();

            if (! $schedule) {
                $schedule = EmployeeSchedule::where('user_id', $record->user_id)
                    ->where('is_default', true)
                    ->first();
            }
        }

        $isOvernight   = $schedule && $schedule->isOvernightShift($date);
        $lunchDuration = $this->getLunchDurationMinutes($date, $schedule);

        return $this->computeHoursWorked(
            $record->time_in_am,
            $record->time_out_am,
            $record->time_in_pm,
            $record->time_out_pm,
            $isOvernight,
            $lunchDuration
        );
    }

    /**
     * Recompute late/undertime/overtime for all unlocked records of a user
     * in a given month (or date range) after a schedule has been assigned/changed.
     */
    public function recomputeForUser(int $userId, string $dateFrom, string $dateTo): int
    {
        $records = DtrRecord::where('user_id', $userId)
            ->where('is_locked', false)
            ->whereBetween('work_date', [$dateFrom, $dateTo])
            ->with('schedule')
            ->get();

        foreach ($records as $record) {
            $this->recompute($record->fresh());
        }

        return $records->count();
    }

    // ── Private helpers ────────────────────────────────────────────────────────

    /**
     * Merge physical biometric logs with explicitly labelled online punches.
     *
     * The combined timeline lets a later online punch disambiguate earlier
     * physical logs (for example 08:00 physical, 12:00 physical, 17:00 online).
     * A value inferred solely from an online timestamp is then removed from any
     * slot other than the slot the employee explicitly selected.
     */
    private function mergePunches(
        \Illuminate\Support\Collection $biometricLogs,
        \Illuminate\Support\Collection $onlinePunches,
        string $dateStr,
        ?EmployeeSchedule $schedule
    ): array {
        if ($onlinePunches->isEmpty()) {
            return $this->parsePunches($biometricLogs, $dateStr, $schedule);
        }

        $fields = ['time_in_am', 'time_out_am', 'time_in_pm', 'time_out_pm'];
        $onlineByType = $onlinePunches
            ->sortBy('punched_at')
            ->keyBy('punch_type');

        if ($biometricLogs->isEmpty()) {
            return array_map(
                fn (string $field) => $onlineByType->get($field)?->punched_at?->format('H:i:s'),
                $fields
            );
        }

        $combinedLogs = $biometricLogs->values();
        foreach ($onlineByType as $punch) {
            $combinedLogs->push(new BiometricLog([
                'log_datetime' => $punch->punched_at,
            ]));
        }

        $merged = $this->parsePunches($combinedLogs, $dateStr, $schedule);
        $physicalTimes = $biometricLogs
            ->map(fn ($log) => Carbon::parse($log->log_datetime)->format('H:i:s'))
            ->flip();

        foreach ($fields as $index => $field) {
            $onlinePunch = $onlineByType->get($field);
            if ($onlinePunch) {
                $merged[$index] = $onlinePunch->punched_at->format('H:i:s');
                continue;
            }

            // Do not let an explicitly labelled online event also populate a
            // second slot merely because it appeared in the combined timeline.
            if ($merged[$index] && ! $physicalTimes->has($merged[$index])) {
                $merged[$index] = null;
            }
        }

        return $merged;
    }

    private function getDayType(
        string $dateStr,
        Carbon $date,
        ?EmployeeSchedule $schedule,
        \Illuminate\Support\Collection $holidays
    ): array {
        $holiday    = $holidays->get($dateStr);
        $isWorkDay  = $schedule ? $schedule->isWorkDay($dateStr) : ! $date->isWeekend();

        if ($holiday) {
            // A half-day / time-range holiday leaves the day a working day with a
            // shorter expected window (see holidayAdjustment()). Only when that
            // window swallows the whole schedule does it behave like a full holiday.
            if ($holiday->excusesWork() && $holiday->isPartial()) {
                $adj = $this->holidayAdjustment($holiday, $dateStr, $schedule);
                if ($adj === null || ! $adj['fully']) {
                    return [$isWorkDay ? 'regular' : 'rest_day', $isWorkDay];
                }
            }

            // work_suspension reuses the 'holiday_special' day type: the DTR print
            // shows the holiday's own name, so no extra dtr_records enum value is needed.
            $dayType = match ($holiday->type) {
                'regular'                              => $isWorkDay ? 'holiday_regular' : 'rest_day_holiday',
                'special_non_working', 'work_suspension' => $isWorkDay ? 'holiday_special' : 'rest_day_holiday',
                default                                => 'regular',
            };
            return [$dayType, $isWorkDay];
        }

        return [$isWorkDay ? 'regular' : 'rest_day', $isWorkDay];
    }

    /**
     * Collect biometric logs that belong to the shift starting on $dateStr.
     *
     * For regular (non-overnight) shifts: all logs on $dateStr.
     * For overnight shifts (time_out < time_in, e.g. 22:00–06:00):
     *   - Logs from $dateStr within [time_in - 2h, midnight)
     *   - Logs from $dateStr+1 within [midnight, time_out + 2h]
     *
     * The ±2h buffer absorbs early arrivals and late departures without
     * accidentally picking up the NEXT shift's punches.
     */
    private function getLogsForShift(
        \Illuminate\Support\Collection $allLogs,
        string $dateStr,
        ?EmployeeSchedule $schedule
    ): \Illuminate\Support\Collection {
        if (! $schedule || ! $schedule->isOvernightShift($dateStr)) {
            // Regular shift: all logs on this calendar date
            return $allLogs->filter(
                fn ($log) => Carbon::parse($log->log_datetime)->toDateString() === $dateStr
            )->values();
        }

        // Overnight shift: collect logs from both the start date and the next day
        $timeIn  = $schedule->getTimeIn($dateStr);
        $timeOut = $schedule->getTimeOut($dateStr);

        $shiftStart = Carbon::parse($dateStr . ' ' . $timeIn)->subHours(2);
        $nextDate   = Carbon::parse($dateStr)->addDay()->toDateString();
        $shiftEnd   = Carbon::parse($nextDate . ' ' . $timeOut)->addHours(2);

        return $allLogs->filter(function ($log) use ($shiftStart, $shiftEnd) {
            $dt = Carbon::parse($log->log_datetime);
            return $dt->gte($shiftStart) && $dt->lte($shiftEnd);
        })->values();
    }

    /**
     * Parse punches for an overnight shift (e.g. 22:00–06:00).
     *
     * Overnight shifts have no lunch break — we use a simple 2-punch model:
     *   first punch = time_in_am (shift start)
     *   last punch  = time_out_pm (shift end, next calendar day)
     *
     * Middle punches are ignored (no lunch break detection for overnight).
     * time_out_am and time_in_pm are always null for overnight shifts.
     */
    private function parsePunchesOvernight(
        \Illuminate\Support\Collection $logs,
        string $dateStr,
        EmployeeSchedule $schedule
    ): array {
        if ($logs->isEmpty()) {
            return [null, null, null, null];
        }

        $sorted  = $logs->sortBy('log_datetime')->values();
        $timeIn  = $schedule->getTimeIn($dateStr);
        $timeOut = $schedule->getTimeOut($dateStr);

        // Build the expected shift window with ±2h buffer
        $nextDate    = Carbon::parse($dateStr)->addDay()->toDateString();
        $windowStart = Carbon::parse($dateStr . ' ' . $timeIn)->subHours(2);
        $windowEnd   = Carbon::parse($nextDate . ' ' . $timeOut)->addHours(2);

        // Filter to only punches within the shift window
        $inWindow = $sorted->filter(function ($log) use ($windowStart, $windowEnd) {
            $dt = Carbon::parse($log->log_datetime);
            return $dt->gte($windowStart) && $dt->lte($windowEnd);
        })->values();

        if ($inWindow->isEmpty()) {
            return [null, null, null, null];
        }

        // First punch = time_in, last punch = time_out
        // Store as H:i:s — the date component is intentionally dropped here
        // because dtr_records.time_in_am/time_out_pm are TIME columns.
        // The date context is preserved via work_date (the shift start date).
        $timeInAm  = Carbon::parse($inWindow->first()->log_datetime)->format('H:i:s');
        $timeOutPm = Carbon::parse($inWindow->last()->log_datetime)->format('H:i:s');

        // If only one punch, treat as time-in only (employee forgot to tap out)
        if ($inWindow->count() === 1) {
            return [$timeInAm, null, null, null];
        }

        return [$timeInAm, null, null, $timeOutPm];
    }

    private function parsePunches(
        \Illuminate\Support\Collection $logs,
        string $dateStr,
        ?EmployeeSchedule $schedule
    ): array {
        if ($logs->isEmpty()) {
            return [null, null, null, null];
        }

        // ── Overnight shift: bypass all noon-based heuristics ────────────────────
        if ($schedule && $schedule->isOvernightShift($dateStr)) {
            return $this->parsePunchesOvernight($logs, $dateStr, $schedule);
        }

        $sorted = $logs->sortBy('log_datetime')->values();
        $count  = $sorted->count();

        // Precompute time-of-day minutes and formatted time strings for each log.
        $mins  = $sorted->map(fn ($l) => $this->logMinutes($l))->values()->all();
        $times = $sorted->map(fn ($l) => Carbon::parse($l->log_datetime)->format('H:i:s'))->values()->all();

        // Break midpoint (12:30 default for standard PH shifts) and PM-in cutoff.
        $breakMinutes  = $this->getBreakMinutes($dateStr, $schedule);
        $pmInCutoffMin = $breakMinutes + 90; // latest a post-lunch return can occur (e.g. 14:00)

        // ── Single punch ──────────────────────────────────────────────────────
        // Noon (12:00 = 720 min) is the hard cutoff for AM_IN:
        // a single punch at or after noon is a PM arrival, never a morning arrival.
        if ($count === 1) {
            if ($mins[0] < 720) {
                return [$times[0], null, null, null]; // morning arrival only
            }
            if ($mins[0] <= $pmInCutoffMin) {
                return [null, null, $times[0], null]; // PM half-day arrival
            }
            return [null, null, null, $times[0]];     // end-of-day departure only
        }

        // ── No morning session: first punch is at noon or later ───────────────
        // The employee has no morning biometric activity (e.g. approved AM leave,
        // late/afternoon-only arrival).  A first punch at or after noon is NEVER
        // placed in AM_IN regardless of the schedule's break midpoint.
        if ($mins[0] >= 720) {
            // With 3+ punches where both first punches are within the PM-in window:
            // the first two may form a short break pattern (AM_OUT + PM_IN).
            if ($count >= 3 && $mins[0] <= $pmInCutoffMin && $mins[1] <= $pmInCutoffMin && $mins[1] > $mins[0]) {
                return [null, $times[0], $times[1], $times[$count - 1]]; // AM_OUT + PM_IN + PM_OUT
            }
            // All other PM-only sessions: first punch is PM-in, last punch is PM-out.
            // Covers employees arriving after $pmInCutoffMin (e.g. approved half-day AM leave at 14:30).
            return [null, null, $times[0], $times[$count - 1]];
        }

        // ── 2+ punches with an AM arrival ─────────────────────────────────────
        // The first punch is always AM-in; the last punch is always PM-out.
        // We never use the device's io_status code because employees frequently
        // press the wrong button (e.g. Break-Out instead of Check-In).
        $timeInAm  = $times[0];
        $timeOutPm = $times[$count - 1];
        $timeOutAm = null;
        $timeInPm  = null;

        // Two punches: the second one is only a credible full-day PM-out if it
        // is at least the same 30-min minimum-session gap used below for a
        // real lunch departure. Biometric readers sometimes log one physical
        // scan twice a few seconds apart — that must not become a fabricated
        // PM-out. A wider gap that still lands before noon is a genuine
        // half-day AM session (e.g. approved half-day leave), not PM-out.
        if ($count === 2) {
            $gapMinutes = $mins[1] - $mins[0];

            if ($gapMinutes < 30) {
                return [$timeInAm, null, null, null];
            }
            if ($mins[1] < 720) {
                return [$timeInAm, $times[1], null, null];
            }

            return [$timeInAm, null, null, $timeOutPm];
        }

        // ── Schedule-relative AM-out window ───────────────────────────────────
        // A punch qualifies as a lunch departure only if it falls within:
        //   [scheduledStart + 60 min, breakMidpoint + 30 min]
        // e.g. [09:00, 13:00] for a standard 08:00 shift.
        // The AM session must also be at least 30 min long.
        $scheduledInMin = 480; // 08:00 default
        if ($schedule) {
            $ti = $schedule->getTimeIn($dateStr);
            if ($ti) {
                $scheduledInMin = $this->timeStrToMinutes(substr($ti, 0, 5));
            }
        }
        $amOutMinMin = $scheduledInMin + 60;  // e.g. 09:00 for an 08:00 shift
        $amOutMaxMin = $breakMinutes + 30;    // e.g. 13:00 for the standard 12:30 break

        // ── Phase 1: scan middle punches for a lunch-break pair ───────────────
        // Previous approach: split all punches at 12:30 into AM / PM buckets.
        // Problem: when AM-out (e.g. 12:05) and PM-in (e.g. 12:08) are both
        // before 12:30 they both land in the AM bucket — the last AM punch
        // becomes time_out_am and the actual PM-in is lost.
        //
        // New approach: scan chronologically through middle punches (indices
        // 1 … count−2).  The first punch that falls within the AM-out window
        // (and satisfies the minimum AM session length) is assigned as AM-out.
        // If the immediately following middle punch is also within the PM-in
        // window it becomes PM-in — regardless of whether both are before or
        // after 12:30.  This correctly handles short lunch gaps of even 1 min.
        $lunchFound = false;
        for ($i = 1; $i <= $count - 2; $i++) {
            $outMin  = $mins[$i];
            $amInMin = $this->timeStrToMinutes(substr($timeInAm, 0, 5));

            if ($outMin < $amOutMinMin || $outMin > $amOutMaxMin) {
                continue; // outside the valid departure window
            }
            if ($outMin - $amInMin < 30) {
                continue; // AM session too short to be a real lunch departure
            }

            $nextIdx = $i + 1;

            // If this is the only remaining middle punch and it falls at or after
            // the break midpoint, it is more likely a PM-in return than a lunch
            // departure — skip it so Phase 2 can assign it as time_in_pm.
            // But only when the array's actual last punch is far enough away to
            // be a credible end-of-day departure: array-boundary parity (how many
            // duplicate taps happened to precede this candidate) must never decide
            // this on its own — a last punch that's itself still within the PM-in
            // window is not a real PM-out, so this candidate is the true AM-out.
            if ($nextIdx > $count - 2 && $outMin >= $breakMinutes && $mins[$count - 1] > $pmInCutoffMin) {
                continue;
            }

            $timeOutAm  = $times[$i];
            $lunchFound = true;

            // Scan forward through remaining middle punches for the first one in a
            // strictly later minute than AM-out. A plain i+1 check fails when the
            // employee taps the reader multiple times in rapid succession — the punch
            // immediately after AM-out may be a same-minute duplicate of that action,
            // so we skip same-minute punches to reach the actual PM-in tap.
            for ($j = $i + 1; $j <= $count - 2; $j++) {
                if ($mins[$j] > $outMin) {
                    $timeInPm = $times[$j];
                    break;
                }
            }
            break; // stop at the first valid AM-out
        }

        // ── Phase 2: standalone PM return (no AM-out found) ──────────────────
        // Employee has a biometric gap at lunch departure but tapped back in.
        // E.g. [08:00, 13:30, 17:00] → time_in_pm = 13:30.
        // No upper-time ceiling: the loop boundary ($i <= $count-2) already
        // ensures the punch is not the final PM-out, and >= $breakMinutes
        // excludes morning punches. Any remaining middle punch after the break
        // midpoint is the best available PM-in candidate.
        if (! $lunchFound) {
            for ($i = 1; $i <= $count - 2; $i++) {
                if ($mins[$i] >= $breakMinutes) {
                    $timeInPm = $times[$i];
                    break;
                }
            }
        }

        // If the last punch is still inside the PM-in window, it is not a
        // credible end-of-day departure. Treat it as the return from lunch
        // and leave PM-out empty until a later biometric/penned punch exists.
        if ($timeOutAm && ! $timeInPm && $timeOutPm) {
            $amOutMin = $this->timeStrToMinutes(substr($timeOutAm, 0, 5));
            $pmOutMin = $this->timeStrToMinutes(substr($timeOutPm, 0, 5));

            if ($pmOutMin > $amOutMin && $pmOutMin <= $pmInCutoffMin) {
                $timeInPm  = $timeOutPm;
                $timeOutPm = null;
            }
        }

        // A time_out_pm that is still before noon and was never resolved
        // into a PM-in (via the swap above) is not a credible end-of-day
        // departure — every punch in the set clustered in the morning (e.g.
        // a bulk import containing device double-taps too close together to
        // ever qualify as a real AM-out). Leave it unset for half-day/
        // needs-review instead of fabricating a full day.
        if ($timeOutPm && ! $timeInPm && $this->timeStrToMinutes(substr($timeOutPm, 0, 5)) < 720) {
            $timeOutPm = null;
        }

        // ── Sanity-check ordering ─────────────────────────────────────────────
        if ($timeInAm && $timeOutAm && $timeOutAm <= $timeInAm) {
            $timeOutAm = null;
        }
        if ($timeInPm && $timeOutPm && $timeOutPm <= $timeInPm) {
            $timeOutPm = null;
        }

        return [$timeInAm, $timeOutAm, $timeInPm, $timeOutPm];
    }

    /** Hazard in-campus time never exceeds a regular 8-hour day. */
    private const IN_CAMPUS_CAP_MINUTES = 480;

    /** @var array<string, ?array{0: string, 1: string}> */
    private array $lunchWindowCache = [];

    /** @var array<string, ?EmployeeSchedule> */
    private array $scheduleCache = [];

    /** @var array<int, Collection> teacher_official_times rows per user, keyed by weekday name */
    private array $officialTimesCache = [];

    /** Reproduces the pre-fix lunch handling (raw schedule lunch, no validation) for impact reports. */
    private bool $legacyLunch = false;

    /**
     * Effect of the lunch-window fix on one record: [old, new] late, undertime
     * and hours, computed from the stored punches (penned entries fill gaps).
     * Null when the lunch fix changes none of them.
     *
     * @return array{late: array{0: float, 1: float}, undertime: array{0: float, 1: float}, hours: array{0: float, 1: float}}|null
     */
    public function lunchImpact(DtrRecord $record): ?array
    {
        $date     = $record->work_date->toDateString();
        $schedule = $record->schedule;
        if (! $schedule || ! $schedule->isWorkDay($date)) {
            return null;
        }

        $inAm  = $record->time_in_am  ?? $record->penned_time_in_am;
        $outAm = $record->time_out_am ?? $record->penned_time_out_am;
        $inPm  = $record->time_in_pm  ?? $record->penned_time_in_pm;
        $outPm = $record->time_out_pm ?? $record->penned_time_out_pm;

        $measure = function () use ($inAm, $outAm, $inPm, $outPm, $date, $schedule) {
            return [
                round($this->computeLateMinutes($inAm, $inPm, $date, $schedule), 2),
                round($this->computeUndertimeMinutes($outAm, $outPm, $date, $schedule), 2),
                round($this->computeHoursWorked(
                    $inAm, $outAm, $inPm, $outPm, false, $this->getLunchDurationMinutes($date, $schedule)
                ), 2),
            ];
        };

        $new = $measure();
        $this->legacyLunch = true;
        try {
            $old = $measure();
        } finally {
            $this->legacyLunch = false;
        }

        if ($old === $new) {
            return null;
        }

        return [
            'late'      => [$old[0], $new[0]],
            'undertime' => [$old[1], $new[1]],
            'hours'     => [$old[2], $new[2]],
        ];
    }

    /**
     * True when the lunch window DTR uses for this date differs from the raw
     * lunch stored on the schedule (malformed or missing) — i.e. records for
     * this date may have been computed against the wrong window.
     */
    public function lunchWindowDiffersFromSchedule(string $dateStr, ?EmployeeSchedule $schedule): bool
    {
        if (! $schedule || $schedule->isOvernightShift($dateStr)) {
            return false;
        }

        $resolved = $this->lunchWindow($dateStr, $schedule);
        $raw      = [$schedule->getLunchStart($dateStr), $schedule->getLunchEnd($dateStr)];

        if ($resolved === null) {
            return false;
        }

        return substr((string) $raw[0], 0, 5) !== substr($resolved[0], 0, 5)
            || substr((string) $raw[1], 0, 5) !== substr($resolved[1], 0, 5);
    }

    /**
     * The validated lunch window DTR computes against for this date — the
     * schedule's own lunch if sane, else the official-time lunch, else null.
     * Public read-only wrapper for printouts (DTR checklist) so they show the
     * same window the computation uses.
     *
     * @return array{0: string, 1: string}|null
     */
    public function resolvedLunchWindow(string $dateStr, ?EmployeeSchedule $schedule): ?array
    {
        return $this->lunchWindow($dateStr, $schedule);
    }

    private function lunchStart(string $dateStr, ?EmployeeSchedule $schedule): ?string
    {
        return $this->lunchWindow($dateStr, $schedule)[0] ?? null;
    }

    private function lunchEnd(string $dateStr, ?EmployeeSchedule $schedule): ?string
    {
        return $this->lunchWindow($dateStr, $schedule)[1] ?? null;
    }

    /**
     * The approved lunch window [start, end] ("H:i:s") for a date, or null when
     * none can be trusted (callers then use the shift-midpoint ±30 min rule).
     *
     * The schedule's own lunch is used only if it is sane — both ends set,
     * end after start, at most 3 h, and inside the shift. A malformed entry
     * (e.g. an AM/PM typo like 12:00–01:46) would otherwise charge hundreds of
     * minutes of late/undertime. In that case, or when the schedule has no
     * lunch, the faculty member's teacher_official_times lunch for that
     * weekday is the fallback.
     *
     * @return array{0: string, 1: string}|null
     */
    private function lunchWindow(string $dateStr, ?EmployeeSchedule $schedule): ?array
    {
        if (! $schedule || $schedule->isOvernightShift($dateStr)) {
            return null;
        }

        if ($this->legacyLunch) {
            $ls = $schedule->getLunchStart($dateStr);
            $le = $schedule->getLunchEnd($dateStr);

            return ($ls && $le) ? [$ls, $le] : null;
        }

        $key = ($schedule->id ?? spl_object_id($schedule)) . '|' . $schedule->user_id . '|' . $dateStr;
        if (array_key_exists($key, $this->lunchWindowCache)) {
            return $this->lunchWindowCache[$key];
        }

        $in  = $schedule->getTimeIn($dateStr);
        $out = $schedule->getTimeOut($dateStr);

        $window = null;
        $candidate = [$schedule->getLunchStart($dateStr), $schedule->getLunchEnd($dateStr)];
        if ($this->isSaneLunch($candidate[0], $candidate[1], $in, $out)) {
            $window = $candidate;
        } elseif ($schedule->user_id) {
            $this->officialTimesCache[$schedule->user_id] ??= \App\Models\FacultyLoading\TeacherOfficialTime::where('user_id', $schedule->user_id)
                ->get()
                ->keyBy('day_of_week');
            $official = $this->officialTimesCache[$schedule->user_id]->get(Carbon::parse($dateStr)->format('l'));
            if ($official && $this->isSaneLunch($official->lunch_start, $official->lunch_end, $in, $out)) {
                $window = [$official->lunch_start, $official->lunch_end];
            }
        }

        return $this->lunchWindowCache[$key] = $window;
    }

    /**
     * True when the schedule carries a lunch entry that cannot be trusted
     * (malformed) and no valid official-time lunch exists to replace it.
     * Lunch-based late/undertime is then skipped rather than charged against a
     * guessed window — the typo'd value (e.g. 22:50-23:50) almost always means
     * a morning lunch, so the midpoint guess would charge phantom minutes.
     * A schedule with simply no lunch entry still uses the midpoint rule.
     */
    private function lunchUnverifiable(string $dateStr, ?EmployeeSchedule $schedule): bool
    {
        if ($this->legacyLunch || ! $schedule || $schedule->isOvernightShift($dateStr)) {
            return false;
        }

        if ($this->lunchWindow($dateStr, $schedule) !== null) {
            return false;
        }

        return (bool) ($schedule->getLunchStart($dateStr) || $schedule->getLunchEnd($dateStr));
    }

    private function isSaneLunch(?string $start, ?string $end, ?string $in, ?string $out): bool
    {
        if (! $start || ! $end) {
            return false;
        }

        $s = $this->timeStrToMinutes($start);
        $e = $this->timeStrToMinutes($end);
        if ($e <= $s || $e - $s > 180) {
            return false;
        }

        if ($in && $out) {
            $i = $this->timeStrToMinutes($in);
            $o = $this->timeStrToMinutes($out);
            if ($o > $i && ($s < $i || $e > $o)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Noon break midpoint in minutes from midnight.
     * Used to:
     *   • detect PM-only sessions (first punch at or after this point)
     *   • derive amOutMaxMin  (breakMinutes + 30, e.g. 13:00)
     *   • derive pmInCutoffMin (breakMinutes + 90, e.g. 14:00)
     *   • find standalone PM-in punches (Phase 2 of parsePunches)
     * Defaults to 12:30 (750 min) for standard PH shifts.
     * For non-standard shifts whose midpoint falls outside 11:00–13:30
     * the schedule midpoint is used instead.
     */
    private function getBreakMinutes(string $dateStr, ?EmployeeSchedule $schedule): int
    {
        // Overnight shifts have no lunch break
        if ($schedule && $schedule->isOvernightShift($dateStr)) {
            return 0;
        }

        if ($schedule) {
            // If explicit lunch times are configured, return their midpoint
            $lunchStart = $this->lunchStart($dateStr, $schedule);
            $lunchEnd   = $this->lunchEnd($dateStr, $schedule);
            if ($lunchStart && $lunchEnd) {
                return intdiv(
                    $this->timeStrToMinutes($lunchStart) + $this->timeStrToMinutes($lunchEnd),
                    2
                );
            }

            $timeIn  = $schedule->getTimeIn($dateStr);
            $timeOut = $schedule->getTimeOut($dateStr);
            if ($timeIn && $timeOut) {
                $mid = intdiv($this->timeStrToMinutes($timeIn) + $this->timeStrToMinutes($timeOut), 2);
                // Only override the standard 12:30 split for genuinely non-noon shifts
                if ($mid < 660 || $mid > 810) { // outside 11:00–13:30
                    return $mid;
                }
            }
        }

        return 750; // 12:30 — midpoint of standard PH noon break
    }

    /**
     * Return the configured lunch duration in minutes for a given date.
     * If lunch_start and lunch_end are configured, computes the difference;
     * otherwise defaults to 60 minutes.
     */
    private function getLunchDurationMinutes(string $dateStr, ?EmployeeSchedule $schedule): int
    {
        if (! $schedule || $schedule->isOvernightShift($dateStr)) {
            return 60;
        }

        $lunchStart = $this->lunchStart($dateStr, $schedule);
        $lunchEnd   = $this->lunchEnd($dateStr, $schedule);

        if ($lunchStart && $lunchEnd) {
            $duration = $this->timeStrToMinutes($lunchEnd) - $this->timeStrToMinutes($lunchStart);
            return max(0, $duration);
        }

        return 60;
    }

    private function logMinutes(\App\Models\HR\BiometricLog $log): int
    {
        $dt = Carbon::parse($log->log_datetime);
        return $dt->hour * 60 + $dt->minute;
    }

    private function timeStrToMinutes(string $time): int
    {
        [$h, $m] = explode(':', $time);
        return (int) $h * 60 + (int) $m;
    }

    private function firstTime(\Illuminate\Support\Collection $logs): ?string
    {
        $log = $logs->first();
        return $log ? Carbon::parse($log->log_datetime)->format('H:i:s') : null;
    }

    private function lastTime(\Illuminate\Support\Collection $logs): ?string
    {
        $log = $logs->last();
        return $log ? Carbon::parse($log->log_datetime)->format('H:i:s') : null;
    }

    private function computeHoursWorked(
        ?string $timeInAm,
        ?string $timeOutAm,
        ?string $timeInPm,
        ?string $timeOutPm,
        bool $isOvernight = false,
        int $lunchDurationMinutes = 60,
        ?array $holidayAdj = null
    ): float {
        $inAm  = $this->floorToMinute($timeInAm);
        $outAm = $this->floorToMinute($timeOutAm);
        $inPm  = $this->floorToMinute($timeInPm);
        $outPm = $this->floorToMinute($timeOutPm);

        // ── All 4 punches: both sessions are fully known ──────────────────────
        if ($inAm && $outAm && $inPm && $outPm) {
            return (
                Carbon::parse($inAm)->diffInMinutes(Carbon::parse($outAm)) +
                Carbon::parse($inPm)->diffInMinutes(Carbon::parse($outPm))
            ) / 60;
        }

        // ── AM in + AM out + PM out, no PM in ─────────────────────────────────
        // AM session is known; estimate PM start as AM out + configured lunch duration.
        if ($inAm && $outAm && ! $inPm && $outPm) {
            $amMinutes    = Carbon::parse($inAm)->diffInMinutes(Carbon::parse($outAm));
            $pmStart      = Carbon::parse($outAm)->addMinutes($lunchDurationMinutes);
            $pmMinutes    = max(0, $pmStart->diffInMinutes(Carbon::parse($outPm), false));
            return ($amMinutes + $pmMinutes) / 60;
        }

        // ── AM in + PM out (no AM out), with or without PM in ─────────────────
        // No AM-out means we can't split sessions — use 2-punch formula.
        if ($inAm && $outPm && ! $outAm) {
            $inCarbon  = Carbon::parse($inAm);
            $outCarbon = Carbon::parse($outPm);
            // For overnight shifts, time_out is on the next day
            if ($isOvernight && $outCarbon->lt($inCarbon)) {
                $outCarbon->addDay();
            }
            $total = $inCarbon->diffInMinutes($outCarbon);
            // No lunch deduction for overnight shifts (no break midpoint)
            if ($isOvernight) {
                return $total / 60;
            }
            // On a half-day / time-range holiday the span may end before lunch (e.g. an
            // afternoon holiday: 08:00-12:00), so only the lunch actually crossed is taken off.
            if ($holidayAdj !== null) {
                $lunchDurationMinutes = max(0, min($this->timeStrToMinutes($outPm), $holidayAdj['lunch_end'])
                    - max($this->timeStrToMinutes($inAm), $holidayAdj['lunch_start']));
            }

            return max(0, $total - $lunchDurationMinutes) / 60;
        }

        // ── AM session only ───────────────────────────────────────────────────
        if ($inAm && $outAm) {
            return Carbon::parse($inAm)->diffInMinutes(Carbon::parse($outAm)) / 60;
        }

        // ── PM session only ───────────────────────────────────────────────────
        if ($inPm && $outPm) {
            return Carbon::parse($inPm)->diffInMinutes(Carbon::parse($outPm)) / 60;
        }

        return 0;
    }

    /**
     * Total late minutes = AM-in late + PM-in late (returning late from lunch).
     * Seconds are discarded; only full minutes are counted.
     */
    private function computeLateMinutes(
        ?string $timeInAm,
        ?string $timeInPm,
        string $dateStr,
        ?EmployeeSchedule $schedule,
        ?array $holidayAdj = null
    ): float {
        if (! $schedule) {
            return 0;
        }

        if ($holidayAdj !== null) {
            return $this->computeLateMinutesPartial($timeInAm, $timeInPm, $dateStr, $schedule, $holidayAdj);
        }

        $breakMinutes = $this->getBreakMinutes($dateStr, $schedule);
        $late         = 0.0;

        // ── AM in late ────────────────────────────────────────────────────────
        // No grace period: any minute past scheduled time-in is counted.
        if ($timeInAm) {
            $scheduledTimeIn = $schedule->getTimeIn($dateStr);
            if ($scheduledTimeIn) {
                $scheduledIn = Carbon::parse($dateStr . ' ' . $scheduledTimeIn);
                $actualIn    = Carbon::parse($dateStr . ' ' . $this->floorToMinute($timeInAm));

                if ($actualIn->gt($scheduledIn)) {
                    $late += $scheduledIn->diffInMinutes($actualIn, true);
                }
            }
        }

        // ── PM in late (returned late from lunch) ─────────────────────────────
        // No grace period: any minute past the expected return time is counted.
        // If lunch_end is configured in the schedule, use it directly;
        // otherwise fall back to break midpoint + 30 min (e.g. 12:30+30 = 13:00).
        // Skip for overnight shifts — they have no lunch break.
        $scheduledIn = $schedule->getTimeIn($dateStr);
        $afternoonShift = $scheduledIn && $this->timeStrToMinutes($scheduledIn) >= 720;

        if ($timeInPm && ! $timeInAm && $afternoonShift) {
            // Afternoon-only shift: the first punch is the shift arrival, not a
            // return from lunch — compare it to the scheduled time-in.
            $expected = Carbon::parse($dateStr . ' ' . $scheduledIn);
            $actual   = Carbon::parse($dateStr . ' ' . $this->floorToMinute($timeInPm));
            if ($actual->gt($expected)) {
                $late += $expected->diffInMinutes($actual, true);
            }
        } elseif ($timeInPm && (! $schedule || ! $schedule->isOvernightShift($dateStr))
            && ! $this->lunchUnverifiable($dateStr, $schedule)) {
            $configuredLunchEnd = $this->lunchEnd($dateStr, $schedule);
            $lunchEnd = $configuredLunchEnd
                ? Carbon::parse($dateStr . ' ' . $configuredLunchEnd)
                : Carbon::parse($dateStr)->startOfDay()->addMinutes($breakMinutes + 30);
            $actualInPm  = Carbon::parse($dateStr . ' ' . $this->floorToMinute($timeInPm));

            if ($actualInPm->gt($lunchEnd)) {
                $late += $lunchEnd->diffInMinutes($actualInPm);
            }
        }

        return $late;
    }

    /**
     * Total undertime minutes = AM-out undertime (left early for lunch)
     *                         + PM-out undertime (left before end of day).
     * Seconds are discarded; only full minutes are counted.
     */
    private function computeUndertimeMinutes(
        ?string $timeOutAm,
        ?string $timeOutPm,
        string $dateStr,
        ?EmployeeSchedule $schedule,
        ?array $holidayAdj = null
    ): float {
        if (! $schedule) {
            return 0;
        }

        if ($holidayAdj !== null) {
            return $this->computeUndertimeMinutesPartial($timeOutAm, $timeOutPm, $dateStr, $schedule, $holidayAdj);
        }

        $breakMinutes = $this->getBreakMinutes($dateStr, $schedule);
        $undertime    = 0.0;

        // ── AM out undertime (left before lunch started) ──────────────────────
        // If lunch_start is configured in the schedule, use it directly;
        // otherwise fall back to break midpoint − 30 min (e.g. 12:30−30 = 12:00).
        // Skip for overnight shifts — they have no lunch break.
        if ($timeOutAm && (! $schedule || ! $schedule->isOvernightShift($dateStr))
            && ! $this->lunchUnverifiable($dateStr, $schedule)) {
            $configuredLunchStart = $this->lunchStart($dateStr, $schedule);
            $lunchStart = $configuredLunchStart
                ? Carbon::parse($dateStr . ' ' . $configuredLunchStart)
                : Carbon::parse($dateStr)->startOfDay()->addMinutes($breakMinutes - 30);
            $actualOutAm  = Carbon::parse($dateStr . ' ' . $this->floorToMinute($timeOutAm));

            if ($actualOutAm->lt($lunchStart)) {
                $undertime += $actualOutAm->diffInMinutes($lunchStart);
            }
        }

        // ── PM out undertime (left before end of day) ─────────────────────────
        if ($timeOutPm) {
            $scheduledTimeOut = $schedule->getTimeOut($dateStr);
            if ($scheduledTimeOut) {
                $scheduledOut = Carbon::parse($dateStr . ' ' . $scheduledTimeOut);
                // For overnight shifts, time_out is on the next calendar day
                if ($schedule->isOvernightShift($dateStr)) {
                    $scheduledOut->addDay();
                }
                $actualOutPm = Carbon::parse($dateStr . ' ' . $this->floorToMinute($timeOutPm));
                // For overnight, actual out may also be next day
                if ($schedule->isOvernightShift($dateStr) && $actualOutPm->lt(Carbon::parse($dateStr . ' 12:00:00'))) {
                    $actualOutPm->addDay();
                }
                if ($actualOutPm->lt($scheduledOut)) {
                    $undertime += $actualOutPm->diffInMinutes($scheduledOut);
                }
            }
        }

        return $undertime;
    }

    /**
     * Overtime for a day worked on a rest day or whole-day holiday. COS: every worked
     * hour is overtime. Plantilla: none — the hours are the basis for a service credit
     * (Teaching) or Compensatory Time Off (Non-Teaching) claim instead.
     */
    private function restDayWorkOvertime(?string $empCategory, float $hoursWorked): float
    {
        return in_array($empCategory, ['COS Teaching', 'COS Non Teaching'], true)
            ? round(max(0, $hoursWorked) * 60, 2)
            : 0.0;
    }

    private function computeOvertimeMinutes(?string $timeOutPm, string $dateStr, ?EmployeeSchedule $schedule): float
    {
        if (! $timeOutPm || ! $schedule) {
            return 0;
        }

        $scheduledTimeOut = $schedule->getTimeOut($dateStr);
        if (! $scheduledTimeOut) {
            return 0;
        }

        $scheduledOut = Carbon::parse($dateStr . ' ' . $scheduledTimeOut);
        if ($schedule->isOvernightShift($dateStr)) {
            $scheduledOut->addDay();
        }
        $actualOut = Carbon::parse($dateStr . ' ' . $this->floorToMinute($timeOutPm));
        if ($schedule->isOvernightShift($dateStr) && $actualOut->lt(Carbon::parse($dateStr . ' 12:00:00'))) {
            $actualOut->addDay();
        }

        if ($actualOut->lte($scheduledOut)) {
            return 0;
        }

        return $actualOut->diffInMinutes($scheduledOut, true);
    }

    // ── Half-day / time-range holidays ────────────────────────────────────────

    /**
     * Fit a partial-day holiday onto one employee's schedule for a date.
     *
     * Returns null when nothing changes for this employee (no schedule, overnight
     * shift, window outside the working day, or an afternoon-start schedule that the
     * window only touches in part). Otherwise HolidayCalendar::fit() plus the lunch
     * boundaries (minutes) the late/undertime rules need:
     *   fully, in, out, excused, required, full_required, lunch_start, lunch_end, lunch_unverifiable
     *
     * @return array<string, mixed>|null
     */
    private function holidayAdjustment(Holiday $holiday, string $dateStr, ?EmployeeSchedule $schedule): ?array
    {
        if (! $schedule || $schedule->isOvernightShift($dateStr)) {
            return null;
        }

        $window  = $holiday->window();
        $timeIn  = $schedule->getTimeIn($dateStr);
        $timeOut = $schedule->getTimeOut($dateStr);
        if (! $window || ! $timeIn || ! $timeOut) {
            return null;
        }

        $in  = $this->timeStrToMinutes($timeIn);
        $out = $this->timeStrToMinutes($timeOut);

        // Same lunch boundaries computeLateMinutes()/computeUndertimeMinutes() use.
        $breakMinutes = $this->getBreakMinutes($dateStr, $schedule);
        $lunchStart   = $this->lunchStart($dateStr, $schedule);
        $lunchEnd     = $this->lunchEnd($dateStr, $schedule);
        $ls = $lunchStart ? $this->timeStrToMinutes($lunchStart) : $breakMinutes - 30;
        $le = $lunchEnd   ? $this->timeStrToMinutes($lunchEnd)   : $breakMinutes + 30;

        $fit = HolidayCalendar::fit($window, $in, $out, $ls, $le);
        if ($fit === null) {
            return null;
        }

        // Afternoon-start schedules (time-in at/after noon) carry their own arrival rule.
        if (! $fit['fully'] && $in >= Holiday::NOON_MINUTE) {
            return null;
        }

        return $fit + [
            'lunch_start'        => $ls,
            'lunch_end'          => $le,
            'lunch_unverifiable' => $this->lunchUnverifiable($dateStr, $schedule),
        ];
    }

    /** Late minutes when the holiday moved the expected arrival and/or dropped the return from lunch. */
    private function computeLateMinutesPartial(
        ?string $timeInAm,
        ?string $timeInPm,
        string $dateStr,
        EmployeeSchedule $schedule,
        array $adj
    ): float {
        $late           = 0.0;
        $newIn          = $adj['in'];
        $afternoonStart = $newIn !== null && $newIn >= $adj['lunch_end'];
        $morningOnly    = $adj['out'] !== null && $adj['out'] <= $adj['lunch_start'];

        // Morning arrival: against the moved start, or the schedule when only the day's end changed.
        // Skipped entirely when the whole morning is excused.
        if ($timeInAm && ! $afternoonStart) {
            $expected = $newIn ?? $this->timeStrToMinutes((string) $schedule->getTimeIn($dateStr));
            $late    += max(0, $this->timeStrToMinutes((string) $this->floorToMinute($timeInAm)) - $expected);
        }

        if ($timeInPm) {
            $actual = $this->timeStrToMinutes((string) $this->floorToMinute($timeInPm));
            if ($afternoonStart) {
                $late += max(0, $actual - $newIn);                  // first expected arrival of the day
            } elseif (! $morningOnly && ! $adj['lunch_unverifiable']) {
                $late += max(0, $actual - $adj['lunch_end']);       // normal return from lunch
            }
        }

        return $late;
    }

    /** Undertime minutes when the holiday moved the expected departure and/or dropped the morning. */
    private function computeUndertimeMinutesPartial(
        ?string $timeOutAm,
        ?string $timeOutPm,
        string $dateStr,
        EmployeeSchedule $schedule,
        array $adj
    ): float {
        $out            = $adj['out'] ?? $this->timeStrToMinutes((string) $schedule->getTimeOut($dateStr));
        $afternoonStart = $adj['in'] !== null && $adj['in'] >= $adj['lunch_end'];
        $morningOnly    = $adj['out'] !== null && $adj['out'] <= $adj['lunch_start'];

        // Morning-only day: whichever punch ended the day is the departure, judged against the early end.
        if ($morningOnly) {
            $leave = $timeOutPm ?? $timeOutAm;

            return $leave
                ? (float) max(0, $out - $this->timeStrToMinutes((string) $this->floorToMinute($leave)))
                : 0.0;
        }

        $undertime = 0.0;
        if ($timeOutAm && ! $afternoonStart && ! $adj['lunch_unverifiable']) {
            $undertime += max(0, $adj['lunch_start'] - $this->timeStrToMinutes((string) $this->floorToMinute($timeOutAm)));
        }
        if ($timeOutPm) {
            $undertime += max(0, $out - $this->timeStrToMinutes((string) $this->floorToMinute($timeOutPm)));
        }

        return $undertime;
    }

    /**
     * present / half_day on a day shortened by a partial holiday. The CSC rule
     * ("arrival + departure = full day") applies to the part of the day that is
     * still expected; otherwise the half-day thresholds scale with the day's length.
     */
    private function partialDayStatus(
        array $adj,
        ?string $timeInAm,
        ?string $timeOutAm,
        ?string $timeInPm,
        ?string $timeOutPm,
        float $hoursWorked,
        float $lateMinutes,
        ?EmployeeSchedule $schedule
    ): string {
        $head = $adj['in'] !== null;
        $tail = $adj['out'] !== null;

        if ($head && ! $tail && ($timeInAm ?? $timeInPm) && $timeOutPm) {
            return 'present';
        }
        if ($tail && ! $head && $timeInAm && ($timeOutPm ?? $timeOutAm)) {
            return 'present';
        }
        if (! $head && ! $tail && $timeInAm && $timeOutPm) {
            return 'present';   // window inside the day: the usual CSC arrival + departure rule
        }

        $ratio = $adj['full_required'] > 0 ? $adj['required'] / $adj['full_required'] : 1;

        if ($hoursWorked < ($schedule?->half_day_hours ?? 4) * $ratio
            || $lateMinutes >= ($schedule?->late_threshold_minutes ?? 240) * $ratio) {
            return 'half_day';
        }

        return 'present';
    }

    /**
     * Truncate a time string to minute precision, discarding seconds.
     * '08:00:59' → '08:00:00',  '17:03:22' → '17:03:00'
     */
    private function floorToMinute(?string $time): ?string
    {
        if (! $time) {
            return null;
        }
        [$h, $m] = explode(':', $time);
        return sprintf('%02d:%02d:00', (int) $h, (int) $m);
    }

    /** Full-time study leave in force on the date, or Partial study leave the employee tagged for that day. */
    private function studyExcused(int $userId, string $date, bool $partialFlag): bool
    {
        $svc = app(StudyLeaveService::class);

        return $svc->periodFor($userId, $date, 'full') !== null
            || ($partialFlag && $svc->periodFor($userId, $date, 'partial') !== null);
    }

    private function getAttendanceStatus(
        \Illuminate\Support\Collection $logs,
        mixed $leave,
        string $dayType,
        float $hoursWorked,
        float $lateMinutes,
        ?EmployeeSchedule $schedule,
        ?string $timeInAm = null,
        ?string $timeOutPm = null,
        ?array $holidayAdj = null,
        array $punches = []
    ): string {
        if ($leave) {
            return 'on_leave';
        }

        if (in_array($dayType, ['holiday_regular', 'holiday_special', 'rest_day_holiday']) && $logs->isEmpty()) {
            return 'holiday';
        }

        if ($logs->isEmpty()) {
            return 'absent';
        }

        // Half-day / time-range holiday: judge presence against the shortened day.
        if ($holidayAdj !== null) {
            return $this->partialDayStatus($holidayAdj, $punches[0] ?? null, $punches[1] ?? null, $punches[2] ?? null, $punches[3] ?? null, $hoursWorked, $lateMinutes, $schedule);
        }
        // CSC Form 48 rule: AM arrival + PM departure = full day present.
        // This takes precedence over the hours-based threshold so that employees
        // who tap in once in the morning and once in the afternoon are not
        // incorrectly flagged as half-day due to schedule mis-configuration.
        if ($timeInAm && $timeOutPm) {
            return 'present';
        }

        $halfDayThreshold = $schedule ? ($schedule->half_day_hours ?? 4) : 4;

        if ($hoursWorked < $halfDayThreshold || $lateMinutes >= ($schedule->late_threshold_minutes ?? 240)) {
            return 'half_day';
        }

        return 'present';
    }
}
