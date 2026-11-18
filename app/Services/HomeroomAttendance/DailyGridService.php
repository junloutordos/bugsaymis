<?php

namespace App\Services\HomeroomAttendance;

use App\Models\FacultyLoading\SchoolYear;
use App\Models\FacultyLoading\Section;
use App\Models\HomeroomAttendance\ActivityRecord;
use App\Models\HomeroomAttendance\AttendanceDate;
use App\Models\HomeroomAttendance\AttendanceRecord;
use App\Models\HomeroomAttendance\AttendanceSetting;
use App\Models\HomeroomAttendance\FlagAttendanceRecord;
use App\Models\HomeroomAttendance\MonthlyReport;
use App\Services\SchoolCalendarService;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Class-record-style grid for the Homeroom Adviser's whole-day attendance:
 * students down, dates across, one quarter at a time.
 *
 * Date columns are the union of
 *   1. dates the adviser has saved (homeroom_attendance_dates), and
 *   2. dates a subject teacher has logged for this section that the adviser
 *      hasn't saved yet — shown as unconfirmed columns with a suggested status
 *      (Absent only when the student was Absent in every subject that day).
 * An unconfirmed column is NOT a school day for the RAP until the adviser
 * saves it, so MonthlyReportService's school-days count is unchanged.
 *
 * Subject dates that only exist because Homeroom's own save synced into them
 * (synced_from_homeroom = true on every row) are ignored — otherwise deleting
 * a day here would make it reappear as a "teacher" column.
 */
class DailyGridService
{
    public function __construct(
        private RosterService $roster,
        private QuarterService $quarters,
        private MonthlyReportService $reports,
        private SchoolCalendarService $calendar,
        private DailyAttendanceService $daily,
        private SubjectComplianceService $compliance,
    ) {
    }

    // ── Read ───────────────────────────────────────────────────────────────────

    public function build(Section $section, SchoolYear $sy, ?string $requestedQuarter): array
    {
        $ranges = $this->quarters->ranges($sy->id);
        $students = $this->roster->studentsForSection($section->id, $sy->id);

        $savedDates = AttendanceDate::where('section_id', $section->id)
            ->where('school_year_id', $sy->id)
            ->orderBy('date')
            ->with('records')
            ->get();
        $savedStrings = $savedDates->toBase()->map(fn ($d) => $d->date->toDateString());

        $derivedDates = $this->teacherDates($section, $sy)
            ->reject(fn ($d) => $savedStrings->contains($d))
            ->values();
        $nonSchool = $this->calendar->nonSchoolDays($derivedDates->all(), $section->levelid);
        $derivedDates = $derivedDates->reject(fn ($d) => in_array($d, $nonSchool, true))->values();

        $bucketsWithData = $savedStrings->merge($derivedDates)
            ->map(fn ($d) => $this->quarters->bucket($ranges, $d))
            ->unique()->values()->all();
        $quarter = $this->quarters->requested($requestedQuarter, $ranges, $bucketsWithData);

        $inQuarter = fn (string $d) => $this->quarters->bucket($ranges, $d) === $quarter;

        $columns = $savedDates->toBase()
            ->filter(fn ($d) => $inQuarter($d->date->toDateString()))
            ->map(fn ($d) => ['date' => $d->date->toDateString(), 'id' => $d->id, 'saved' => true])
            ->concat(
                $derivedDates->filter($inQuarter)->map(fn ($d) => ['date' => $d, 'id' => null, 'saved' => false]),
            )
            ->sortBy('date')->values();

        // Time-bounded suspensions leave the day open; the column just says which hours were suspended.
        $windows = $this->calendar->windowsFor($columns->pluck('date')->all(), $section->levelid);
        $columns = $columns->map(fn ($c) => isset($windows[$c['date']]) ? $c + ['windows' => $windows[$c['date']]] : $c);   // key only on affected days

        $columnDates = $columns->pluck('date')->all();
        $suggestions = $this->suggestions($section, $sy, $columns->where('saved', false)->pluck('date')->all());
        $cutClass = $this->cutClassMarks($section, $columnDates);
        $events = $this->eventMarks($section, $columnDates);

        $incidents = $this->reports->cuttingIncidents(
            $section->id,
            Carbon::parse($sy->start_date ?? '2000-01-01')->startOfDay(),
            Carbon::parse($sy->end_date ?? '2100-01-01')->endOfDay(),
        );
        $cuttingInQuarter = $incidents->filter(fn ($i) => $inQuarter(Carbon::parse($i->date)->toDateString()))
            ->groupBy('student_id');

        $savedInQuarter = $savedDates->filter(fn ($d) => $inQuarter($d->date->toDateString()));
        $recordsByDate = $savedInQuarter->mapWithKeys(fn ($d) => [$d->date->toDateString() => $d->records->keyBy('student_id')]);
        $deductions = AttendanceSetting::deductionPoints();

        $rows = $students->map(function ($student) use ($columns, $recordsByDate, $suggestions, $cutClass, $events, $cuttingInQuarter, $savedInQuarter, $deductions) {
            $cells = [];
            foreach ($columns as $col) {
                $record = $col['saved'] ? $recordsByDate->get($col['date'])?->get($student->id) : null;
                $cc = $cutClass[$student->id][$col['date']] ?? null;

                $cells[$col['date']] = [
                    'status'    => $record?->status ?? ($col['saved'] ? 'present' : ($suggestions[$student->id][$col['date']] ?? 'present')),
                    'iu'        => (bool) ($record?->incomplete_uniform ?? false),
                    'excused'   => $record?->excused_status ?? 'n_a',
                    'remarks'   => $record?->remarks,
                    'explicit'  => $record !== null,
                    'cc'        => $cc,
                ];
                if ($ev = $events[$student->id][$col['date']] ?? null) {
                    $cells[$col['date']]['events'] = $ev;   // key only on days with something to show
                }
            }

            $studentRecords = $savedInQuarter
                ->flatMap(fn ($d) => $d->records->where('student_id', $student->id))
                ->values();
            $cutting = $cuttingInQuarter->get($student->id, collect())->count();

            return [
                'student_id' => $student->id,
                'name'       => trim("{$student->lastname}, {$student->firstname} {$student->middlename}"),
                'sex'        => $student->sex,
                'cells'      => $cells,
                'cutting'    => $cutting,
                'totals'     => $this->reports->tally($studentRecords, $cutting, $savedInQuarter->count(), $deductions),
            ];
        })->values();

        return [
            'quarter'    => $quarter,
            'tabs'       => $this->quarters->tabs($ranges, $bucketsWithData),
            'hasCalendar' => $ranges->isNotEmpty(),
            'columns'    => $columns->all(),
            'students'   => $rows->all(),
            'deductions' => $deductions,
            'compliance' => $this->complianceFor($section, $sy, $quarter),
            'rapChecks'  => $this->rapChecks($section, $sy, $students, $savedDates, $incidents, $inQuarter, $deductions),
        ];
    }

    /**
     * Per-date "who has / hasn't logged their class attendance" for the column
     * strip, plus school days nobody logged at all. The full subject × date
     * matrix is a separate lazy endpoint.
     */
    private function complianceFor(Section $section, SchoolYear $sy, int $quarter): array
    {
        $matrix = $this->compliance->matrix($section, $sy, $quarter);

        return [
            'byDate'         => (object) $matrix['byDate'],
            'noneLoggedDays' => $matrix['noneLoggedDays'],
            'summary'        => $matrix['summary'],
        ];
    }

    /** Distinct dates a subject teacher logged for this section (excluding Homeroom-synced-only dates). */
    private function teacherDates(Section $section, SchoolYear $sy): Collection
    {
        return DB::table('class_record_attendance_dates as cad')
            ->join('class_record_quarters as crq', 'crq.id', '=', 'cad.class_record_quarter_id')
            ->join('class_records as cr', 'cr.id', '=', 'crq.class_record_id')
            ->where('cr.section_id', $section->id)
            ->where('cr.school_year_id', $sy->id)
            ->whereExists(function ($q) {
                $q->select(DB::raw(1))
                    ->from('class_record_attendance_records as car')
                    ->whereColumn('car.class_record_attendance_date_id', 'cad.id')
                    ->where('car.synced_from_homeroom', false);
            })
            ->distinct()
            ->pluck('cad.date')
            ->map(fn ($d) => Carbon::parse($d)->toDateString())
            ->unique()->sort()->values();
    }

    /**
     * Suggested whole-day status for unconfirmed columns: Absent only when the
     * student has subject records for the day and every one says Absent.
     *
     * @param  array<int, string>  $dates
     * @return array<int, array<string, string>>  student_id => date => status
     */
    private function suggestions(Section $section, SchoolYear $sy, array $dates): array
    {
        if ($dates === []) {
            return [];
        }

        $rows = DB::table('class_record_attendance_records as car')
            ->join('class_record_attendance_dates as cad', 'cad.id', '=', 'car.class_record_attendance_date_id')
            ->join('class_record_students as crs', 'crs.id', '=', 'car.class_record_student_id')
            ->join('class_record_quarters as crq', 'crq.id', '=', 'crs.class_record_quarter_id')
            ->join('class_records as cr', 'cr.id', '=', 'crq.class_record_id')
            ->where('cr.section_id', $section->id)
            ->where('cr.school_year_id', $sy->id)
            ->whereIn('cad.date', $dates)
            ->groupBy('crs.student_id', 'cad.date')
            ->select('crs.student_id', 'cad.date', DB::raw('COUNT(*) as total'), DB::raw("SUM(car.status = 'absent') as absent"))
            ->get();

        $out = [];
        foreach ($rows as $row) {
            $out[$row->student_id][Carbon::parse($row->date)->toDateString()] =
                ((int) $row->total > 0 && (int) $row->absent === (int) $row->total) ? 'absent' : 'present';
        }

        return $out;
    }

    /**
     * Read-only Flag Ceremony / Retreat and Activity markers for the day — context beside the whole-day status,
     * never part of it (these events cover only part of the day, so they stay out of the RAP formula).
     * Only non-present marks are returned: [{code:'FC'|'FR'|'ACT', status:'absent'|'tardy', label:string}].
     *
     * @param  array<int, string>  $dates
     * @return array<int, array<string, list<array{code:string,status:string,label:string}>>>  student_id => date => marks
     */
    private function eventMarks(Section $section, array $dates): array
    {
        if ($dates === []) {
            return [];
        }

        $out = [];

        $flags = FlagAttendanceRecord::query()
            ->whereIn('status', ['absent', 'tardy'])
            ->whereHas('attendanceDate', fn ($q) => $q->where('section_id', $section->id)->whereIn('date', $dates))
            ->with('attendanceDate:id,date,event_type')
            ->get();
        foreach ($flags as $r) {
            $isCeremony = $r->attendanceDate->event_type === 'flag_ceremony';
            $out[$r->student_id][$r->attendanceDate->date->toDateString()][] = [
                'code'   => $isCeremony ? 'FC' : 'FR',
                'status' => $r->status,
                'label'  => ($isCeremony ? 'Flag Ceremony' : 'Flag Retreat').' — '.ucfirst($r->status),
            ];
        }

        $activities = ActivityRecord::query()
            ->where(fn ($q) => $q->where('am_status', 'absent')->orWhere('pm_status', 'absent'))
            ->whereHas('activityLog', fn ($q) => $q->where('section_id', $section->id)->whereIn('activity_date', $dates))
            ->with('activityLog')
            ->get();
        foreach ($activities as $r) {
            $missed = collect(['am' => 'AM', 'pm' => 'PM'])
                ->filter(fn ($label, $half) => $r->activityLog->heldSession($half) && $r->{$half.'_status'} === 'absent');
            if ($missed->isEmpty()) {
                continue;
            }
            $out[$r->student_id][$r->activityLog->activity_date->toDateString()][] = [
                'code'   => 'ACT',
                'status' => 'absent',
                'label'  => $r->activityLog->title.' — absent '.$missed->implode(' + '),
            ];
        }

        return $out;
    }

    /**
     * Read-only CC / ECC markers from the subject teachers' Cut Class marks.
     *
     * @param  array<int, string>  $dates
     * @return array<int, array<string, string>>  student_id => date => 'cc'|'ecc'
     */
    private function cutClassMarks(Section $section, array $dates): array
    {
        if ($dates === []) {
            return [];
        }

        $rows = DB::table('class_record_attendance_records as car')
            ->join('class_record_attendance_dates as cad', 'cad.id', '=', 'car.class_record_attendance_date_id')
            ->join('class_record_students as crs', 'crs.id', '=', 'car.class_record_student_id')
            ->join('class_record_quarters as crq', 'crq.id', '=', 'crs.class_record_quarter_id')
            ->join('class_records as cr', 'cr.id', '=', 'crq.class_record_id')
            ->where('cr.section_id', $section->id)
            ->where('car.status', 'cut_class')
            ->whereIn('cad.date', $dates)
            ->select('crs.student_id', 'cad.date', 'car.excused_status')
            ->get();

        $out = [];
        foreach ($rows as $row) {
            $date = Carbon::parse($row->date)->toDateString();
            $mark = $row->excused_status === 'excused' ? 'ecc' : 'cc';
            // An unexcused mark on any subject wins over an excused one.
            if (($out[$row->student_id][$date] ?? null) !== 'cc') {
                $out[$row->student_id][$date] = $mark;
            }
        }

        return $out;
    }

    /**
     * Recompute each month touched by this quarter with the shared RAP formula
     * and compare against the stored Record on Attendance and Punctuality.
     */
    private function rapChecks(Section $section, SchoolYear $sy, Collection $students, Collection $savedDates, Collection $incidents, \Closure $inQuarter, array $deductions): array
    {
        $months = $savedDates
            ->filter(fn ($d) => $inQuarter($d->date->toDateString()))
            ->map(fn ($d) => [$d->date->year, $d->date->month])
            ->unique(fn ($ym) => $ym[0].'-'.$ym[1])
            ->sort()->values();

        if ($months->isEmpty()) {
            return [];
        }

        $reports = MonthlyReport::where('section_id', $section->id)
            ->with('lines')
            ->get()
            ->keyBy(fn ($r) => $r->year.'-'.$r->month);

        $checks = [];
        foreach ($months as [$year, $month]) {
            $monthDates = $savedDates->filter(fn ($d) => $d->date->year === $year && $d->date->month === $month);
            $report = $reports->get($year.'-'.$month);
            $label = Carbon::create($year, $month, 1)->format('F Y');

            if (! $report) {
                $checks[] = [
                    'year' => $year, 'month' => $month, 'label' => $label, 'report_id' => null, 'status' => null,
                    'stale' => false, 'school_days_rap' => null, 'school_days_grid' => $monthDates->count(), 'mismatches' => (object) [],
                ];
                continue;
            }

            $monthIncidents = $incidents
                ->filter(fn ($i) => Carbon::parse($i->date)->year === $year && Carbon::parse($i->date)->month === $month)
                ->groupBy('student_id');
            $lines = $report->lines->keyBy('student_id');
            $mismatches = [];

            foreach ($students as $student) {
                $records = $monthDates->flatMap(fn ($d) => $d->records->where('student_id', $student->id))->values();
                $tally = $this->reports->tally(
                    $records,
                    $monthIncidents->get($student->id, collect())->count(),
                    $monthDates->count(),
                    $deductions,
                );
                $line = $lines->get($student->id);

                if (! $line) {
                    $mismatches[$student->id] = ['not in report'];
                    continue;
                }

                $fields = [];
                if (abs((float) $line->days_present - $tally['days_present']) > 0.005) {
                    $fields[] = 'days present';
                }
                foreach (['tardy_count' => 'tardy', 'excused_absences' => 'excused absences', 'unexcused_absences' => 'unexcused absences', 'cutting_count' => 'cutting', 'inc_uniform_count' => 'incomplete uniform'] as $col => $name) {
                    if ((int) $line->{$col} !== $tally[$col]) {
                        $fields[] = $name;
                    }
                }
                if ($fields) {
                    $mismatches[$student->id] = $fields;
                }
            }

            $schoolDaysDiffer = (int) $report->school_days_count !== $monthDates->count();
            $checks[] = [
                'year' => $year, 'month' => $month, 'label' => $label, 'report_id' => $report->id, 'status' => $report->status,
                'stale' => $schoolDaysDiffer || $mismatches !== [],
                'school_days_rap' => (int) $report->school_days_count,
                'school_days_grid' => $monthDates->count(),
                'mismatches' => (object) $mismatches,
            ];
        }

        return $checks;
    }

    // ── Write ──────────────────────────────────────────────────────────────────

    /** Adds a school day for the section with every student Present; no-op if it already exists. */
    public function addDate(Section $section, SchoolYear $sy, string $date, int $userId): AttendanceDate
    {
        abort_unless(
            $this->calendar->isSchoolDay($date, $section->levelid),
            422,
            'That date is a weekend, holiday or suspension on the Academic Calendar.',
        );

        $existing = AttendanceDate::where('section_id', $section->id)->where('date', $date)->first();
        if ($existing) {
            return $existing;
        }

        $rows = $this->roster->studentsForSection($section->id, $sy->id)
            ->map(fn ($s) => ['student_id' => $s->id, 'status' => 'present'])
            ->all();
        abort_if($rows === [], 422, 'This section has no enrolled students.');

        return $this->daily->saveDay($section->id, $sy->id, $date, $userId, $rows);
    }

    public function deleteDate(AttendanceDate $date): void
    {
        abort_if(
            $date->records()->where('excused_status', '<>', 'n_a')->exists(),
            422,
            'This date contains resolved attendance (admission slip) and cannot be removed.',
        );

        $date->delete();
    }

    /**
     * @param  array<int, array{date:string, student_id:int, status:string, incomplete_uniform?:bool, remarks?:?string}>  $records
     */
    public function saveCells(Section $section, SchoolYear $sy, int $userId, array $records): void
    {
        $rosterIds = $this->roster->studentsForSection($section->id, $sy->id)->pluck('id')->flip();

        DB::transaction(function () use ($section, $sy, $userId, $records, $rosterIds) {
            foreach (collect($records)->groupBy('date') as $date => $rows) {
                abort_if(
                    $rows->contains(fn ($r) => ! $rosterIds->has((int) $r['student_id'])),
                    422,
                    'One or more students are not on this section\'s roster.',
                );

                $existing = AttendanceDate::where('section_id', $section->id)->where('date', $date)->with('records')->first();
                abort_if(
                    ! $existing && ! $this->calendar->isSchoolDay($date, $section->levelid),
                    422,
                    'That date is a weekend, holiday or suspension on the Academic Calendar.',
                );

                $resolved = $existing
                    ? $existing->records->where('excused_status', '<>', 'n_a')->keyBy('student_id')
                    : collect();

                $payload = [];
                foreach ($rows as $row) {
                    $current = $resolved->get((int) $row['student_id']);
                    abort_if(
                        $current && $current->status !== $row['status'],
                        422,
                        'Resolved attendance cannot be changed. Contact the Registrar if a correction is required.',
                    );

                    $remarks = isset($row['remarks']) ? trim((string) $row['remarks']) : '';
                    $payload[] = [
                        'student_id'         => (int) $row['student_id'],
                        'status'             => $row['status'],
                        'incomplete_uniform' => (bool) ($row['incomplete_uniform'] ?? false),
                        'remarks'            => $row['status'] !== 'present' && $remarks !== '' ? $remarks : null,
                    ];
                }

                $this->daily->saveDay($section->id, $sy->id, $date, $userId, $payload);
            }
        });
    }
}
