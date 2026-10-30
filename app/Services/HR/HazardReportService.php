<?php

namespace App\Services\HR;

use App\Models\HR\DtrRecord;
use App\Models\HR\HazardExposureNote;
use App\Models\HR\UserHazardRiskLevel;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Builds the monthly Hazard Report — replicates PSHS-CRC's "List of Personnel
 * by Exposure Risk Level and Actual Exposure" roster (previously kept as a
 * hand-maintained spreadsheet).
 *
 * Actual Exposure days: a day counts as 1 full day at >=6 effective hours
 * present, 0.5 day at 4-6 hours, and is not counted below 4. "Effective
 * hours" excludes gate-pass deducted time (not actual on-site presence).
 * WFH days and official-travel days never count. A day involving
 * self-declared "penned" data only counts on the strength of its VERIFIED
 * (biometric/online) punches alone until HR approves the penned entry
 * (penned_reviewed_at set).
 *
 * DOST Approved Hazard Risk Level (Low/High/For Certification) is resolved
 * from UserHazardRiskLevel as of the report's END date (date_to), not
 * "whatever is current" — so a report generated for a past period keeps
 * showing what was certified back then even after a later reclassification.
 * "For Certification" is computed on the Low-risk column/tiers pending
 * DOST's certification.
 *
 * Rate of Hazard Allowance is tiered off the Actual Exposure day count:
 *   Low column:  <8 days = 10%, 8-14.99 = 12%, >=15 = 15%
 *   High column: <8 days = 15%, 8-14.99 = 23%, >=15 = 30%
 */
class HazardReportService
{
    private const FULL_DAY_THRESHOLD = 6.0;

    private const HALF_DAY_THRESHOLD = 4.0;

    private const LOW_RATE_TIERS = [
        ['min' => 15, 'rate' => 0.15],
        ['min' => 8,  'rate' => 0.12],
        ['min' => 0,  'rate' => 0.10],
    ];

    private const HIGH_RATE_TIERS = [
        ['min' => 15, 'rate' => 0.30],
        ['min' => 8,  'rate' => 0.23],
        ['min' => 0,  'rate' => 0.15],
    ];

    public function __construct(private DTRService $dtrService)
    {
    }

    /**
     * @return array{non_teaching: Collection, teaching: Collection}
     */
    public function generate(string $dateFrom, string $dateTo): array
    {
        $users = User::employees()
            ->where('status', 'active')
            ->whereIn('emp_category', ['Plantilla Teaching', 'Plantilla Non-Teaching'])
            // Office/secondary accounts have no biometric badge; staff on study leave are tagged in Faculty List.
            ->whereNotNull('badge_id')
            ->where('badge_id', '<>', '')
            ->where(fn ($q) => $q->where('on_study_leave', false)->orWhereNull('on_study_leave'))
            ->orderBy('name')
            ->get(['id', 'name', 'position', 'emp_category']);

        $recordsByUser = DtrRecord::with('leaveApplication.leaveType')
            ->whereIn('user_id', $users->pluck('id'))
            ->whereBetween('work_date', [$dateFrom, $dateTo])
            ->orderBy('work_date')
            ->get()
            ->groupBy('user_id');

        $notesByUser = HazardExposureNote::where('period_from', $dateFrom)
            ->where('period_to', $dateTo)
            ->whereIn('user_id', $users->pluck('id'))
            ->get()
            ->keyBy('user_id');

        // Batched instead of one hazardRiskLevelAsOf() query per employee —
        // effective_date is guaranteed strictly increasing per user (see
        // UserHazardRiskLevel::creating()), but sortByDesc()->first() is a
        // cheap safety net against ever picking the wrong row if that ever
        // isn't true.
        $riskLevelsByUser = UserHazardRiskLevel::whereIn('user_id', $users->pluck('id'))
            ->effectiveOn($dateTo)
            ->get()
            ->groupBy('user_id')
            ->map(fn (Collection $rows) => $rows->sortByDesc('effective_date')->first());

        $rows = $users->map(function (User $user) use ($recordsByUser, $notesByUser, $riskLevelsByUser, $dateFrom, $dateTo) {
            $records = $recordsByUser->get($user->id, collect());

            $riskLevel   = $riskLevelsByUser->get($user->id)?->risk_level;
            $isHigh      = $riskLevel === 'high';
            $workingDays = $records->where('day_type', 'regular')->count();

            $fullDays = 0;
            $halfDays = 0;
            $halfDayDates = [];

            foreach ($records as $record) {
                $weight = $this->dayWeight($record);

                if ($weight === 1.0) {
                    $fullDays++;
                } elseif ($weight === 0.5) {
                    $halfDays++;

                    if (in_array($record->attendance_status, ['present', 'half_day'], true) && ! $record->is_travel) {
                        $halfDayDates[] = Carbon::parse($record->work_date);
                    }
                }
            }

            $exposureDays = $fullDays + ($halfDays * 0.5);
            $note         = $notesByUser->get($user->id);

            return [
                'user_id'                     => $user->id,
                'name'                        => $user->name,
                'position'                    => $user->position,
                'emp_category'                => $user->emp_category,
                'risk_level'                  => $riskLevel,
                'working_days'                => $workingDays,
                'low_days'                    => $isHigh ? null : $exposureDays,
                'high_days'                   => $isHigh ? $exposureDays : null,
                'rate'                        => $this->tierRate($isHigh ? self::HIGH_RATE_TIERS : self::LOW_RATE_TIERS, $exposureDays),
                'remarks'                     => $this->buildRemarks($records, $halfDayDates, $dateFrom, $dateTo, $note),
                'note'                        => $note?->note,
                'is_reclassification_pending' => (bool) $note?->is_reclassification_pending,
            ];
        });

        return [
            'non_teaching' => $rows->filter(fn ($r) => str_contains($r['emp_category'], 'Non-Teaching'))->values(),
            'teaching'     => $rows->reject(fn ($r) => str_contains($r['emp_category'], 'Non-Teaching'))->values(),
        ];
    }

    private function tierRate(array $tiers, float $days): float
    {
        foreach ($tiers as $tier) {
            if ($days >= $tier['min']) {
                return $tier['rate'];
            }
        }

        return end($tiers)['rate'];
    }

    private function dayWeight(DtrRecord $record): float
    {
        if ($record->attendance_status === 'wfh' || $record->is_travel) {
            return 0.0;
        }

        $hasPennedData = $record->penned_time_in_am || $record->penned_time_out_am
            || $record->penned_time_in_pm || $record->penned_time_out_pm
            || $record->penned_submitted_at;

        $hoursWorked = (float) $record->hours_worked;
        if ($hasPennedData && ! $record->penned_reviewed_at) {
            // Don't credit the pending self-declared portion — only the
            // verified punches count until HR reviews it.
            $hoursWorked = $this->dtrService->computeVerifiedHoursWorked($record);
        }

        $effectiveHours = max(0, $hoursWorked - ((float) $record->gatepass_deduction_minutes / 60));

        if ($effectiveHours >= self::FULL_DAY_THRESHOLD) {
            return 1.0;
        }

        if ($effectiveHours >= self::HALF_DAY_THRESHOLD) {
            return 0.5;
        }

        return 0.0;
    }

    /**
     * Best-effort narrative remarks from DTR data (WFH / Leave / Official
     * Business / Absent / Gatepass-hour-bracket / half-day-hours dates), with
     * HR's own free-text note and CAE flag appended. Judgment calls like "no
     * accomplishment report" live only in that HR note — they cannot be
     * derived from attendance data.
     */
    private function buildRemarks(Collection $records, array $halfDayDates, string $dateFrom, string $dateTo, ?HazardExposureNote $note): string
    {
        $wfhDates      = [];
        $absentDates   = [];
        $leaveGroups   = [];
        $travelGroups  = [];
        $gatepassByBracket = [
            'at least 6 hours'        => [],
            'between 4 and 6 hours'   => [],
            'less than 4 hours'       => [],
        ];

        foreach ($records as $record) {
            $date = Carbon::parse($record->work_date);

            if ($record->attendance_status === 'wfh') {
                $wfhDates[] = $date;
            } elseif ($record->attendance_status === 'on_leave' && $record->leaveApplication) {
                $label = $record->leaveApplication->leaveType->name ?? 'Leave';
                $leaveGroups[$label][] = $date;
            } elseif ($record->is_travel || $record->attendance_status === 'on_official_business') {
                $label = trim((string) $record->travel_remarks) ?: 'Official Business';
                $travelGroups[$label][] = $date;
            } elseif ($record->attendance_status === 'absent') {
                $absentDates[] = $date;
            }

            $gpMinutes = (float) $record->gatepass_deduction_minutes;
            if ($gpMinutes > 0) {
                $hours   = $gpMinutes / 60;
                $bracket = $hours >= self::FULL_DAY_THRESHOLD
                    ? 'at least 6 hours'
                    : ($hours >= self::HALF_DAY_THRESHOLD ? 'between 4 and 6 hours' : 'less than 4 hours');
                $gatepassByBracket[$bracket][] = $date;
            }
        }

        $lines = [];

        if ($wfhDates) {
            $lines[] = 'WFH: '.$this->formatDateList($wfhDates);
        }
        foreach ($leaveGroups as $label => $dates) {
            $lines[] = "{$label}: ".$this->formatDateList($dates);
        }
        foreach ($travelGroups as $label => $dates) {
            $lines[] = "{$label}: ".$this->formatDateList($dates);
        }
        if ($absentDates) {
            $lines[] = 'Absent: '.$this->formatDateList($absentDates);
        }
        if ($halfDayDates) {
            $lines[] = '4≤ hours<6: '.$this->formatDateList($halfDayDates);
        }
        foreach ($gatepassByBracket as $bracket => $dates) {
            if ($dates) {
                $lines[] = 'Gatepass: '.$this->formatDateList($dates)." ({$bracket})";
            }
        }

        if (! $lines) {
            $lines[] = 'Complete Attendance for '.$this->periodLabel($dateFrom, $dateTo);
        }

        if ($note?->note) {
            $lines[] = trim($note->note);
        }
        if ($note?->is_reclassification_pending) {
            $lines[] = 'Certificate of Actual Exposure (CAE) is attached in support of reclassification.';
        }

        return implode("\n", $lines);
    }

    private function periodLabel(string $dateFrom, string $dateTo): string
    {
        $from = Carbon::parse($dateFrom);
        $to   = Carbon::parse($dateTo);

        return $from->isSameMonth($to) ? $from->format('F Y') : $from->format('M j, Y').' to '.$to->format('M j, Y');
    }

    /**
     * @param  Carbon[]  $dates
     */
    private function formatDateList(array $dates): string
    {
        usort($dates, fn (Carbon $a, Carbon $b) => $a <=> $b);

        $first = $dates[0];
        $sameMonth = collect($dates)->every(fn (Carbon $d) => $d->isSameMonth($first) && $d->isSameYear($first));

        if ($sameMonth) {
            $days = array_map(fn (Carbon $d) => (string) $d->day, $dates);

            return $first->format('F').' '.$this->joinWithAmpersand($days).', '.$first->format('Y');
        }

        return $this->joinWithAmpersand(array_map(fn (Carbon $d) => $d->format('F j, Y'), $dates));
    }

    /**
     * @param  string[]  $items
     */
    private function joinWithAmpersand(array $items): string
    {
        if (count($items) <= 1) {
            return $items[0] ?? '';
        }

        $last = array_pop($items);

        return implode(', ', $items).' & '.$last;
    }
}
