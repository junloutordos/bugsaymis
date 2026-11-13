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
 * Actual Exposure days: a day counts as 1 full day at >=6 hours in campus,
 * 0.5 day at 4 to <6 hours, and is not counted below 4. "Hours in campus"
 * (DTRService::inCampusBreakdown) are the punches clipped to the employee's
 * official time — early arrival and overtime don't count — minus lunch and
 * minus the time actually outside on an approved gate pass, capped at 8.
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
     * @param  bool  $withDaily  include each row's day-by-day breakdown (Excel "Daily Breakdown" sheet)
     * @return array{non_teaching: Collection, teaching: Collection}
     */
    public function generate(string $dateFrom, string $dateTo, bool $withDaily = false): array
    {
        $users = $this->rosterQuery()->orderBy('name')->get(['id', 'name', 'position', 'emp_category', 'badge_id']);

        $recordsByUser = DtrRecord::with(['leaveApplication.leaveType', 'schedule'])
            ->whereIn('user_id', $users->pluck('id'))
            ->whereBetween('work_date', [$dateFrom, $dateTo])
            ->orderBy('work_date')
            ->get()
            ->groupBy('user_id');

        $passesByBadge = $this->dtrService->gatepassPassesForBadges(
            $users->pluck('badge_id')->map(fn ($b) => (string) $b)->all(), $dateFrom, $dateTo
        );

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

        $rows = $users->map(function (User $user) use ($recordsByUser, $passesByBadge, $notesByUser, $riskLevelsByUser, $dateFrom, $dateTo, $withDaily) {
            $days = $this->classifyDays(
                $recordsByUser->get($user->id, collect()),
                $passesByBadge[(string) $user->badge_id] ?? []
            );

            $riskLevel    = $riskLevelsByUser->get($user->id)?->risk_level;
            $isHigh       = $riskLevel === 'high';
            $workingDays  = collect($days)->where('day_type', 'regular')->count();
            $exposureDays = (float) collect($days)->sum('credit');
            $note         = $notesByUser->get($user->id);

            $row = [
                'user_id'                     => $user->id,
                'name'                        => $user->name,
                'position'                    => $user->position,
                'emp_category'                => $user->emp_category,
                'risk_level'                  => $riskLevel,
                'working_days'                => $workingDays,
                'days_not_in_campus'          => max(0, $workingDays - $exposureDays),
                'low_days'                    => $isHigh ? null : $exposureDays,
                'high_days'                   => $isHigh ? $exposureDays : null,
                'rate'                        => $this->tierRate($isHigh ? self::HIGH_RATE_TIERS : self::LOW_RATE_TIERS, $exposureDays),
                'gatepass_days'               => collect($days)->filter(fn ($d) => $d['gatepasses'])->count(),
                'incomplete_days'             => collect($days)->where('incomplete', true)->count(),
                'remarks'                     => $this->buildRemarks($days, $dateFrom, $dateTo, $note),
                'note'                        => $note?->note,
                'is_reclassification_pending' => (bool) $note?->is_reclassification_pending,
            ];

            if ($withDaily) {
                $row['daily'] = $this->presentDays($days);
            }

            return $row;
        });

        return [
            'non_teaching' => $rows->filter(fn ($r) => str_contains($r['emp_category'], 'Non-Teaching'))->values(),
            'teaching'     => $rows->reject(fn ($r) => str_contains($r['emp_category'], 'Non-Teaching'))->values(),
        ];
    }

    /**
     * One employee's day-by-day basis for the period — what the report page
     * shows when a row is expanded.
     */
    public function dailyBreakdown(User $user, string $dateFrom, string $dateTo): array
    {
        $records = DtrRecord::with(['leaveApplication.leaveType', 'schedule'])
            ->where('user_id', $user->id)
            ->whereBetween('work_date', [$dateFrom, $dateTo])
            ->orderBy('work_date')
            ->get();

        $passes = $this->dtrService->gatepassPassesForBadges([(string) $user->badge_id], $dateFrom, $dateTo);

        return $this->presentDays($this->classifyDays($records, $passes[(string) $user->badge_id] ?? []));
    }

    /** Active Plantilla employees on the hazard roster (the people the module can show). */
    public function rosterQuery()
    {
        return User::employees()
            ->where('status', 'active')
            ->whereIn('emp_category', ['Plantilla Teaching', 'Plantilla Non-Teaching'])
            // Office/secondary accounts have no biometric badge; staff on study leave are tagged in Faculty List.
            ->whereNotNull('badge_id')
            ->whereNotIn('badge_id', ['', '0'])
            ->where(fn ($q) => $q->where('on_study_leave', false)->orWhereNull('on_study_leave'));
    }

    /**
     * Classify every DTR day of one employee: where they were, how long they
     * were in campus, and the Actual Exposure credit that earns.
     *
     * @param  array<string, list<array{out: int, in: int, undertime: bool}>>  $passesByDate
     * @return list<array<string, mixed>>
     */
    private function classifyDays(Collection $records, array $passesByDate): array
    {
        $days = [];

        foreach ($records as $record) {
            $date   = Carbon::parse($record->work_date);
            $passes = $passesByDate[$date->toDateString()] ?? [];

            $kind  = 'campus';
            $label = null;
            if ($record->attendance_status === 'wfh') {
                $kind = 'wfh';
            } elseif ($record->attendance_status === 'on_leave' && $record->leaveApplication) {
                $kind  = 'leave';
                $label = $record->leaveApplication->leaveType->name ?? 'Leave';
            } elseif ($record->is_travel || $record->attendance_status === 'on_official_business') {
                $kind  = 'travel';
                $label = trim((string) $record->travel_remarks) ?: 'Official Business';
            } elseif ($record->attendance_status === 'absent') {
                $kind = 'absent';
            } elseif ($record->attendance_status === 'holiday') {
                $kind = 'holiday';
            }

            $hasPennedData = $record->penned_time_in_am || $record->penned_time_out_am
                || $record->penned_time_in_pm || $record->penned_time_out_pm
                || $record->penned_submitted_at;
            // Don't credit the pending self-declared portion — only the
            // verified punches count until HR reviews it.
            $pendingPenned = $hasPennedData && ! $record->penned_reviewed_at;

            $minutes    = 0;
            $official   = null;
            $incomplete = false;
            // WFH and official travel are never on-site, whatever the DTR hours say.
            if ($kind !== 'wfh' && ! $record->is_travel) {
                $breakdown = $this->dtrService->inCampusBreakdown($record, $passes, $pendingPenned);
                $official  = $breakdown['official'];
                // Punches exist but don't pair up (e.g. a lone time-in).
                $incomplete = $breakdown['minutes'] === null && (float) $record->hours_worked <= 0
                    && ($record->time_in_am || $record->time_out_am || $record->time_in_pm || $record->time_out_pm);
                $minutes   = $breakdown['minutes']
                    // No usable punch pair: a reviewed/manual record still
                    // carries its (gate-pass-net) hours; a pending one earns nothing.
                    ?? ($pendingPenned ? 0 : (int) round(min(8, (float) $record->hours_worked) * 60));
            }

            $days[] = [
                'date'           => $date,
                'day_type'       => $record->day_type,
                'kind'           => $kind,
                'label'          => $label,
                'status'         => $record->attendance_status,
                'official'       => $official,
                'time_in'        => $record->time_in_am ?? $record->time_in_pm ?? $record->penned_time_in_am ?? $record->penned_time_in_pm,
                'time_out'       => $record->time_out_pm ?? $record->time_out_am ?? $record->penned_time_out_pm ?? $record->penned_time_out_am,
                'gatepasses'     => $passes,
                'minutes'        => $minutes,
                'credit'         => $this->creditFor($minutes),
                'pending_penned' => $pendingPenned,
                'incomplete'     => (bool) $incomplete,
            ];
        }

        return $days;
    }

    private function creditFor(int $minutes): float
    {
        if ($minutes >= self::FULL_DAY_THRESHOLD * 60) {
            return 1.0;
        }

        return $minutes >= self::HALF_DAY_THRESHOLD * 60 ? 0.5 : 0.0;
    }

    /** Display-ready version of classifyDays() for the page and the Excel sheet. */
    private function presentDays(array $days): array
    {
        return array_map(fn (array $d) => [
            'date'           => $d['date']->toDateString(),
            'status'         => match ($d['kind']) {
                'wfh'    => 'WFH',
                'leave'  => $d['label'],
                'travel' => $d['label'],
                'absent'  => 'Absent',
                'holiday' => 'Holiday',
                default   => in_array($d['day_type'], ['regular', null], true) ? 'In campus' : 'In campus (non-working day)',
            },
            'kind'           => $d['kind'],
            'official_time'  => $d['official'] ? $this->clock($d['official'][0]).' – '.$this->clock($d['official'][1]) : null,
            'time_in'        => $d['time_in'] ? Carbon::parse($d['time_in'])->format('g:i A') : null,
            'time_out'       => $d['time_out'] ? Carbon::parse($d['time_out'])->format('g:i A') : null,
            'gatepasses'     => array_map(fn ($p) => $this->clock($p['out']).' – '.$this->clock($p['in']), $d['gatepasses']),
            'in_campus'      => $this->duration($d['minutes']),
            'minutes'        => $d['minutes'],
            'credit'         => $d['credit'],
            'pending_penned' => $d['pending_penned'],
            'incomplete'     => $d['incomplete'],
        ], $days);
    }

    /** Minutes from midnight → "9:28 AM". */
    private function clock(int $minutes): string
    {
        return Carbon::today()->addMinutes($minutes)->format('g:i A');
    }

    /** Minutes → "4h 52m". */
    private function duration(int $minutes): string
    {
        return intdiv($minutes, 60).'h '.str_pad((string) ($minutes % 60), 2, '0', STR_PAD_LEFT).'m';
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

    /**
     * Best-effort narrative remarks from the classified days (WFH / Leave /
     * Official Business / Absent, hours in campus on short days, and each
     * gate pass with its actual recorded times), with HR's own free-text
     * note and CAE flag appended. Judgment calls like "no accomplishment
     * report" live only in that HR note — they cannot be derived from
     * attendance data.
     */
    private function buildRemarks(array $days, string $dateFrom, string $dateTo, ?HazardExposureNote $note): string
    {
        $wfhDates     = [];
        $absentDates  = [];
        $leaveGroups  = [];
        $travelGroups = [];
        $halfDays     = [];
        $shortDays    = [];
        $gatepassLines = [];

        foreach ($days as $day) {
            $date = $day['date'];

            match ($day['kind']) {
                'wfh'    => $wfhDates[] = $date,
                'leave'  => $leaveGroups[$day['label']][] = $date,
                'travel' => $travelGroups[$day['label']][] = $date,
                'absent' => $absentDates[] = $date,
                default  => null,
            };

            if ($day['kind'] !== 'campus') {
                continue;
            }

            if ($day['gatepasses']) {
                $times = implode('; ', array_map(
                    fn ($p) => 'out '.$this->clock($p['out']).', in '.$this->clock($p['in']),
                    $day['gatepasses']
                ));
                $gatepassLines[] = 'Gatepass '.$date->format('M j').": {$times} — in campus ".$this->duration($day['minutes'])
                    .' ('.$this->creditLabel($day['credit']).')';
            } elseif ($day['credit'] < 1.0) {
                $entry = $date->format('M j').' ('.($day['incomplete'] ? 'incomplete punches' : $this->duration($day['minutes']))
                    .($day['pending_penned'] ? ', penned entry pending HR review' : '').')';

                if ($day['credit'] === 0.5) {
                    $halfDays[] = $entry;
                } else {
                    $shortDays[] = $entry;
                }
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
        if ($halfDays) {
            $lines[] = '4 to <6 hours in campus: '.implode(', ', $halfDays);
        }
        if ($shortDays) {
            $lines[] = 'Less than 4 hours in campus: '.implode(', ', $shortDays);
        }
        array_push($lines, ...$gatepassLines);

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

    private function creditLabel(float $credit): string
    {
        return $credit === 1.0 ? '1 day' : ($credit === 0.5 ? '0.5 day' : 'not counted');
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
