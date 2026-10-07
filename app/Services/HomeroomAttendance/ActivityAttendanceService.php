<?php

namespace App\Services\HomeroomAttendance;

use App\Models\HomeroomAttendance\ActivityLog;
use App\Models\HomeroomAttendance\ActivityRecord;
use App\Models\HomeroomAttendance\AttendanceDate;
use App\Models\HomeroomAttendance\AttendanceRecord;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\FacultyLoading\Section;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class ActivityAttendanceService
{
    public function __construct(private RosterService $roster, private QuarterService $quarters)
    {
    }

    /**
     * Read-only quarter grid: activities across (each split AM / PM), students
     * down. Activities are still logged through the Create form — a one-off
     * event with per-session attendance doesn't fit click-to-cycle cells.
     */
    public function grid(Section $section, SchoolYear $sy, ?string $requestedQuarter): array
    {
        $ranges = $this->quarters->ranges($sy->id);
        $students = $this->roster->studentsForSection($section->id, $sy->id);

        $logs = ActivityLog::where('section_id', $section->id)
            ->whereBetween('activity_date', [
                Carbon::parse($sy->start_date ?? '2000-01-01')->toDateString(),
                Carbon::parse($sy->end_date ?? '2100-01-01')->toDateString(),
            ])
            ->orderBy('activity_date')->orderBy('id')
            ->with('records')
            ->get();

        $bucketsWithData = $logs->map(fn ($l) => $this->quarters->bucket($ranges, $l->activity_date->toDateString()))
            ->unique()->values()->all();
        $quarter = $this->quarters->requested($requestedQuarter, $ranges, $bucketsWithData);

        $inQuarter = $logs->filter(fn ($l) => $this->quarters->bucket($ranges, $l->activity_date->toDateString()) === $quarter)->values();
        $recordsByLog = $inQuarter->mapWithKeys(fn ($l) => [$l->id => $l->records->keyBy('student_id')]);

        $rows = $students->map(function ($student) use ($inQuarter, $recordsByLog) {
            $cells = [];
            $attended = 0;
            $missed = 0;
            foreach ($inQuarter as $log) {
                $record = $recordsByLog->get($log->id)?->get($student->id);
                $cells[$log->id] = $record ? ['am' => $record->am_status, 'pm' => $record->pm_status, 'remarks' => $record->remarks] : null;
                if ($record) {
                    foreach ([$record->am_status, $record->pm_status] as $session) {
                        $session === 'present' ? $attended++ : $missed++;
                    }
                }
            }

            return [
                'student_id' => $student->id,
                'name'       => trim("{$student->lastname}, {$student->firstname} {$student->middlename}"),
                'sex'        => $student->sex,
                'cells'      => $cells,
                'totals'     => ['attended' => $attended, 'missed' => $missed],
            ];
        })->values();

        return [
            'quarter'     => $quarter,
            'tabs'        => $this->quarters->tabs($ranges, $bucketsWithData),
            'hasCalendar' => $ranges->isNotEmpty(),
            'activities'  => $inQuarter->map(fn ($l) => [
                'id' => $l->id, 'title' => $l->title, 'date' => $l->activity_date->toDateString(), 'is_off_campus' => $l->is_off_campus,
            ])->all(),
            'students'    => $rows->all(),
        ];
    }

    /**
     * @param  array<int, array{student_id:int, am_status:string, pm_status:string, remarks?:?string}>  $rows
     */
    public function record(
        int $sectionId,
        int $schoolYearId,
        string $title,
        string $activityDate,
        bool $isOffCampus,
        int $userId,
        array $rows,
    ): ActivityLog {
        return DB::transaction(function () use ($sectionId, $schoolYearId, $title, $activityDate, $isOffCampus, $userId, $rows) {
            $log = ActivityLog::create([
                'section_id'    => $sectionId,
                'title'         => $title,
                'activity_date' => $activityDate,
                'is_off_campus' => $isOffCampus,
                'created_by'    => $userId,
            ]);

            foreach ($rows as $row) {
                ActivityRecord::create([
                    'homeroom_activity_log_id' => $log->id,
                    'student_id'                => $row['student_id'],
                    'am_status'                 => $row['am_status'],
                    'pm_status'                 => $row['pm_status'],
                    'remarks'                   => $row['remarks'] ?? null,
                ]);
            }

            // A whole-day activity is the operative record for that date when
            // no regular Daily Attendance was taken (e.g. an all-day/off-campus
            // event) — mirror each student's derived whole-day status into
            // homeroom_attendance_records so the monthly report sees it,
            // without overwriting a Daily entry that already exists for that day.
            if (! AttendanceDate::where('section_id', $sectionId)->where('date', $activityDate)->exists()) {
                $attendanceDate = AttendanceDate::create([
                    'section_id'     => $sectionId,
                    'school_year_id' => $schoolYearId,
                    'date'           => $activityDate,
                    'taken_by'       => $userId,
                ]);

                foreach ($log->records as $record) {
                    AttendanceRecord::create([
                        'homeroom_attendance_date_id' => $attendanceDate->id,
                        'student_id'                  => $record->student_id,
                        'status'                      => $record->whole_day_status,
                        'remarks'                     => 'Auto-derived from activity: '.$title,
                    ]);
                }
            }

            return $log->load('records.student');
        });
    }
}
