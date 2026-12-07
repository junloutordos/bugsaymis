<?php

namespace App\Services\HR;

use App\Models\Division;
use App\Models\HR\DtrRecord;
use App\Models\User;

class AttendanceMonitoringService
{
    private const STATUS_LABELS = [
        'present'               => 'Present',
        'half_day'              => 'Half Day',
        'absent'                => 'Absent',
        'on_leave'              => 'On Leave',
        'holiday'               => 'Holiday',
        'wfh'                   => 'WFH',
        'on_official_business'  => 'Official Business',
        'on_study_leave'        => 'Study Leave',
        'not_yet_recorded'      => 'Not Yet Recorded',
    ];

    /**
     * Administrator / OCD / HR (and anyone holding the permission who does not head a division): campus-wide, optionally
     * narrowed to one division. A Division Chief is locked to their own division. Used by the page and by Dyna.
     *
     * @return array{0: ?int, 1: bool} [division id to show, whether this is the campus lens]
     */
    public function lens(User $user, ?int $requestedDivisionId = null): array
    {
        $ownDivisionId = Division::where('division_chief_id', $user->id)->value('id');
        $isCampusLens = $user->isSuperAdmin() || $user->hasRole('OCD') || $user->hasRole('HR') || ! $ownDivisionId;

        return [$isCampusLens ? ($requestedDivisionId ?: null) : $ownDivisionId, $isCampusLens];
    }

    /** @return array{roster: array<int, array<string, mixed>>, summary: array<string, int>} */
    public function buildRoster(?int $divisionId, string $date): array
    {
        $isToday = $date === now()->toDateString();

        $users = User::employees()
            ->where('status', '<>', 'inactive')
            ->whereNotNull('badge_id')
            ->when($divisionId, fn ($q) => $q->where('division_id', $divisionId))
            ->orderBy('name')
            ->get();

        $records = DtrRecord::whereIn('user_id', $users->pluck('id'))
            ->where('work_date', $date)
            ->get()
            ->keyBy('user_id');

        $roster = $users->map(function (User $user) use ($records, $isToday) {
            $record = $records->get($user->id);

            $status = $record
                ? $record->attendance_status
                : ($isToday ? 'not_yet_recorded' : 'absent');

            // A manually-edited/penned entry has no meaningful device/WFH
            // origin to color-code, regardless of what source produced the
            // original punch — flag it distinctly rather than showing a
            // (now stale) source. Exception: an Administrator's correction
            // is shown as if untouched (falls back to the original source)
            // since only HR edits should carry the "(Manual)" label.
            $punchSource = ($record?->time_manually_edited && ! $record?->manually_edited_by_admin)
                ? 'manual'
                : $record?->source;

            return [
                'user_id'      => $user->id,
                'name'         => $user->name,
                'badge_id'     => $user->badge_id,
                'time_in_am'   => $record?->time_in_am,
                'time_out_am'  => $record?->time_out_am,
                'time_in_pm'   => $record?->time_in_pm,
                'time_out_pm'  => $record?->time_out_pm,
                'hours_worked' => $record?->hours_worked,
                'late_minutes' => $record?->late_minutes,
                'status'       => $status,
                'status_label' => self::STATUS_LABELS[$status] ?? ucfirst(str_replace('_', ' ', $status)),
                'punch_source' => $punchSource,
            ];
        })->values()->all();

        $summary = array_fill_keys(array_keys(self::STATUS_LABELS), 0);
        foreach ($roster as $row) {
            $summary[$row['status']] = ($summary[$row['status']] ?? 0) + 1;
        }

        return ['roster' => $roster, 'summary' => $summary];
    }
}
