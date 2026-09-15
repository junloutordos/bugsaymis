<?php

namespace App\Services\HR;

use App\Models\HR\DtrRecord;
use App\Models\Office;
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
        'not_yet_recorded'      => 'Not Yet Recorded',
    ];

    /** @return array{roster: array<int, array<string, mixed>>, summary: array<string, int>} */
    public function buildRoster(?int $divisionId, string $date): array
    {
        $isToday = $date === now()->toDateString();

        $users = User::employees()
            ->where('status', '<>', 'inactive')
            ->when($divisionId, fn ($q) => $q->where('division_id', $divisionId))
            ->with(['division:id,division_name'])
            ->orderBy('name')
            ->get();

        $records = DtrRecord::whereIn('user_id', $users->pluck('id'))
            ->where('work_date', $date)
            ->get()
            ->keyBy('user_id');

        // users.office is a legacy free-text string column that shadows the
        // office() BelongsTo relation on magic property access (Eloquent
        // checks real attributes before relations) — $user->office returns
        // that raw string, not an Office model, so it can never be eager
        // loaded/accessed the normal way. Look names up by office_id
        // instead, batched to avoid N+1.
        $officeNames = Office::whereIn('id', $users->pluck('office_id')->filter())
            ->pluck('name', 'id');

        $roster = $users->map(function (User $user) use ($records, $officeNames, $isToday) {
            $record = $records->get($user->id);

            $status = $record
                ? $record->attendance_status
                : ($isToday ? 'not_yet_recorded' : 'absent');

            return [
                'user_id'      => $user->id,
                'name'         => $user->name,
                'division'     => $user->division?->division_name,
                'office'       => $user->office_id ? ($officeNames[$user->office_id] ?? null) : null,
                'time_in_am'   => $record?->time_in_am,
                'time_out_am'  => $record?->time_out_am,
                'time_in_pm'   => $record?->time_in_pm,
                'time_out_pm'  => $record?->time_out_pm,
                'hours_worked' => $record?->hours_worked,
                'late_minutes' => $record?->late_minutes,
                'status'       => $status,
                'status_label' => self::STATUS_LABELS[$status] ?? ucfirst(str_replace('_', ' ', $status)),
            ];
        })->values()->all();

        $summary = array_fill_keys(array_keys(self::STATUS_LABELS), 0);
        foreach ($roster as $row) {
            $summary[$row['status']] = ($summary[$row['status']] ?? 0) + 1;
        }

        return ['roster' => $roster, 'summary' => $summary];
    }
}
