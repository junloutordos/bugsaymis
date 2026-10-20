<?php

namespace App\Services\HomeroomAttendance;

use App\Models\HomeroomAttendance\ActivityLog;
use App\Models\HomeroomAttendance\ActivityRecord;
use App\Models\HomeroomAttendance\AttendanceDate;
use App\Models\HomeroomAttendance\AttendanceRecord;
use App\Models\HomeroomAttendance\MonthlyReport;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\FacultyLoading\Section;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class ActivityAttendanceService
{
    private const MIRROR_REMARK = 'Auto-derived from activity: ';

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
                $cells[$log->id] = $record ? [
                    'am'      => $log->heldSession('am') ? $record->am_status : null,
                    'pm'      => $log->heldSession('pm') ? $record->pm_status : null,
                    'remarks' => $record->remarks,
                ] : null;
                if ($record) {
                    foreach (['am', 'pm'] as $half) {
                        if (! $log->heldSession($half)) {
                            continue;
                        }
                        $record->{$half.'_status'} === 'present' ? $attended++ : $missed++;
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
                'id' => $l->id, 'title' => $l->title, 'date' => $l->activity_date->toDateString(), 'is_off_campus' => $l->is_off_campus, 'session' => $l->session,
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
        string $session = 'whole',
    ): ActivityLog {
        return DB::transaction(function () use ($sectionId, $schoolYearId, $title, $activityDate, $isOffCampus, $userId, $rows, $session) {
            $this->assertMonthOpen($sectionId, $activityDate);

            $log = ActivityLog::create([
                'section_id'    => $sectionId,
                'title'         => $title,
                'activity_date' => $activityDate,
                'is_off_campus' => $isOffCampus,
                'session'       => $session,
                'created_by'    => $userId,
            ]);

            $this->writeRecords($log, $rows);
            $this->mirrorToDaily($log->load('records'), $schoolYearId, $userId);

            return $log->load('records.student');
        });
    }

    /**
     * Edit a saved activity: header fields plus each student's statuses. A row
     * with `included` false is removed (or never created); a roster student who
     * had no record yet (e.g. enrolled after the activity) is added when included.
     *
     * @param  array<int, array{student_id:int, included?:bool, am_status:string, pm_status:string, remarks?:?string}>  $rows
     */
    public function update(
        ActivityLog $log,
        int $schoolYearId,
        string $title,
        string $activityDate,
        bool $isOffCampus,
        string $session,
        int $userId,
        array $rows,
    ): ActivityLog {
        return DB::transaction(function () use ($log, $schoolYearId, $title, $activityDate, $isOffCampus, $session, $userId, $rows) {
            $oldDate = $log->activity_date->toDateString();
            $oldTitle = $log->title;
            $this->assertMonthOpen($log->section_id, $oldDate);
            $this->assertMonthOpen($log->section_id, $activityDate);

            $this->removeMirror($log->section_id, $oldDate, $oldTitle);

            $log->update([
                'title'         => $title,
                'activity_date' => $activityDate,
                'is_off_campus' => $isOffCampus,
                'session'       => $session,
                'updated_by'    => $userId,
            ]);

            $keep = collect($rows)->filter(fn ($r) => $r['included'] ?? true);
            $log->records()->whereNotIn('student_id', $keep->pluck('student_id'))->delete();
            foreach ($keep as $row) {
                ActivityRecord::updateOrCreate(
                    ['homeroom_activity_log_id' => $log->id, 'student_id' => $row['student_id']],
                    [
                        'am_status' => $row['am_status'],
                        'pm_status' => $row['pm_status'],
                        'remarks'   => $row['remarks'] ?? null,
                    ],
                );
            }

            $this->mirrorToDaily($log->load('records'), $schoolYearId, $userId);

            return $log->load('records.student');
        });
    }

    public function delete(ActivityLog $log): void
    {
        DB::transaction(function () use ($log) {
            $date = $log->activity_date->toDateString();
            $this->assertMonthOpen($log->section_id, $date);
            $this->removeMirror($log->section_id, $date, $log->title);
            $log->delete();   // records cascade
        });
    }

    private function writeRecords(ActivityLog $log, array $rows): void
    {
        foreach ($rows as $row) {
            ActivityRecord::create([
                'homeroom_activity_log_id' => $log->id,
                'student_id'                => $row['student_id'],
                'am_status'                 => $row['am_status'],
                'pm_status'                 => $row['pm_status'],
                'remarks'                   => $row['remarks'] ?? null,
            ]);
        }
    }

    /**
     * A whole-day activity is the operative record for that date when no
     * regular Daily Attendance was taken (e.g. an all-day/off-campus event) —
     * mirror each student's derived whole-day status into
     * homeroom_attendance_records so the monthly report sees it, without
     * overwriting a Daily entry that already exists for that day. Half-day
     * activities never mirror: students are still expected in class for the
     * other half, so Daily Attendance is taken as normal.
     */
    private function mirrorToDaily(ActivityLog $log, int $schoolYearId, int $userId): void
    {
        $date = $log->activity_date->toDateString();
        if ($log->session !== 'whole' || AttendanceDate::where('section_id', $log->section_id)->where('date', $date)->exists()) {
            return;
        }

        $attendanceDate = AttendanceDate::create([
            'section_id'     => $log->section_id,
            'school_year_id' => $schoolYearId,
            'date'           => $date,
            'taken_by'       => $userId,
        ]);

        foreach ($log->records as $record) {
            AttendanceRecord::create([
                'homeroom_attendance_date_id' => $attendanceDate->id,
                'student_id'                  => $record->student_id,
                'status'                      => $record->whole_day_status,
                'remarks'                     => self::MIRROR_REMARK.$log->title,
            ]);
        }
    }

    /**
     * Remove the Daily Attendance this activity auto-created — recognised by
     * every row still carrying its "Auto-derived" remark. A date the adviser
     * (or anyone) has since touched through Daily Attendance is left alone.
     */
    private function removeMirror(int $sectionId, string $date, string $title): void
    {
        $day = AttendanceDate::where('section_id', $sectionId)->where('date', $date)->with('records')->first();
        if (! $day || $day->records->isEmpty()) {
            return;
        }

        if ($day->records->every(fn ($r) => $r->remarks === self::MIRROR_REMARK.$title)) {
            $day->delete();   // records cascade
        }
    }

    /** A submitted/approved Monthly Report is final — block edits that would change its month. */
    private function assertMonthOpen(int $sectionId, string $date): void
    {
        $when = Carbon::parse($date);
        $locked = MonthlyReport::where('section_id', $sectionId)
            ->where('year', $when->year)->where('month', $when->month)
            ->where('status', '!=', 'draft')
            ->exists();

        abort_if($locked, 422, 'The Monthly Report for '.$when->format('F Y').' has already been submitted. Cancel the submission (or ask the coordinator to return it) before changing activities in that month.');
    }
}
