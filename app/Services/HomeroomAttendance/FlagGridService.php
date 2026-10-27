<?php

namespace App\Services\HomeroomAttendance;

use App\Models\FacultyLoading\SchoolYear;
use App\Models\FacultyLoading\Section;
use App\Models\HomeroomAttendance\FlagAttendanceDate;

/**
 * Class-record-style quarter grid for Flag Ceremony / Flag Retreat. Unlike
 * Daily Attendance there is nothing to derive from subject teachers: the
 * adviser adds each ceremony date by hand, and every student starts Present.
 */
class FlagGridService
{
    public function __construct(
        private RosterService $roster,
        private QuarterService $quarters,
        private FlagAttendanceService $flag,
        private AdmissionSlipService $slips,
    ) {
    }

    public function build(Section $section, SchoolYear $sy, string $eventType, ?string $requestedQuarter): array
    {
        $ranges = $this->quarters->ranges($sy->id);
        $students = $this->roster->studentsForSection($section->id, $sy->id);

        $dates = FlagAttendanceDate::where('section_id', $section->id)
            ->where('school_year_id', $sy->id)
            ->where('event_type', $eventType)
            ->orderBy('date')
            ->with('records')
            ->get();

        $bucketsWithData = $dates->map(fn ($d) => $this->quarters->bucket($ranges, $d->date->toDateString()))
            ->unique()->values()->all();
        $quarter = $this->quarters->requested($requestedQuarter, $ranges, $bucketsWithData);

        $inQuarter = $dates->filter(fn ($d) => $this->quarters->bucket($ranges, $d->date->toDateString()) === $quarter)->values();
        $recordsByDate = $inQuarter->mapWithKeys(fn ($d) => [$d->date->toDateString() => $d->records->keyBy('student_id')]);

        $rows = $students->map(function ($student) use ($inQuarter, $recordsByDate) {
            $cells = [];
            $totals = ['present' => 0, 'absent' => 0, 'tardy' => 0];
            foreach ($inQuarter as $d) {
                $key = $d->date->toDateString();
                $record = $recordsByDate->get($key)?->get($student->id);
                $status = $record?->status ?? 'present';
                $cells[$key] = [
                    'status'   => $status,
                    'remarks'  => $record?->remarks,
                    'explicit' => $record !== null,
                    // Set by the Registrar's Class Admission Slip; the cell is read-only once resolved.
                    'excused'  => $record?->excused_status ?? 'n_a',
                    'slip_id'  => $record?->admission_slip_id,
                ];
                $totals[$status]++;
            }

            return [
                'student_id' => $student->id,
                'name'       => trim("{$student->lastname}, {$student->firstname} {$student->middlename}"),
                'sex'        => $student->sex,
                'cells'      => $cells,
                'totals'     => $totals,
            ];
        })->values();

        return [
            'quarter'     => $quarter,
            'tabs'        => $this->quarters->tabs($ranges, $bucketsWithData),
            'hasCalendar' => $ranges->isNotEmpty(),
            'columns'     => $inQuarter->map(fn ($d) => ['date' => $d->date->toDateString(), 'id' => $d->id, 'saved' => true])->all(),
            'students'    => $rows->all(),
        ];
    }

    /** Adviser-added ceremony date, every student Present; no-op if it already exists. */
    public function addDate(Section $section, SchoolYear $sy, string $eventType, string $date, int $userId): FlagAttendanceDate
    {
        $existing = $this->flag->findDate($section->id, $eventType, $date);
        if ($existing) {
            return $existing;
        }

        $rows = $this->roster->studentsForSection($section->id, $sy->id)
            ->map(fn ($s) => ['student_id' => $s->id, 'status' => 'present'])
            ->all();
        abort_if($rows === [], 422, 'This section has no enrolled students.');

        return $this->flag->saveDay($section->id, $sy->id, $eventType, $date, $userId, $rows);
    }

    /**
     * @param  array<int, array{date:string, student_id:int, status:string, remarks?:?string}>  $records
     */
    public function saveCells(Section $section, SchoolYear $sy, string $eventType, int $userId, array $records): void
    {
        $rosterIds = $this->roster->studentsForSection($section->id, $sy->id)->pluck('id')->flip();

        foreach (collect($records)->groupBy('date') as $date => $rows) {
            abort_if(
                $rows->contains(fn ($r) => ! $rosterIds->has((int) $r['student_id'])),
                422,
                'One or more students are not on this section\'s roster.',
            );

            // Only dates the adviser already added — a stray date here would
            // silently create a ceremony day nobody asked for.
            $attendanceDate = $this->flag->findDate($section->id, $eventType, $date);
            abort_unless($attendanceDate, 422, 'Add the date first before recording attendance for it.');

            // A record a Class Admission Slip already resolved is read-only: changing it (e.g. back to Present)
            // would leave the slip pointing at an attendance row that is no longer an infraction.
            $existing = $attendanceDate->records->keyBy('student_id');
            abort_if(
                $rows->contains(function ($r) use ($existing) {
                    $record = $existing->get((int) $r['student_id']);

                    return $record && $record->admission_slip_id !== null && $record->status !== $r['status'];
                }),
                422,
                'A Class Admission Slip was already issued for one of these records, so its status can no longer be changed.',
            );

            $payload = $rows->map(function ($row) {
                $remarks = isset($row['remarks']) ? trim((string) $row['remarks']) : '';

                return [
                    'student_id' => (int) $row['student_id'],
                    'status'     => $row['status'],
                    'remarks'    => $row['status'] !== 'present' && $remarks !== '' ? $remarks : null,
                ];
            })->all();

            $saved = $this->flag->saveDay($section->id, $sy->id, $eventType, $date, $userId, $payload);

            // An absence/tardy recorded after the same day's whole-day slip was issued rides on that slip.
            $touched = collect($payload)->pluck('student_id')->flip();
            foreach ($saved->records as $record) {
                if ($touched->has($record->student_id)) {
                    $this->slips->linkFlagToExistingSlip($record, $date, $eventType);
                }
            }
        }
    }
}
