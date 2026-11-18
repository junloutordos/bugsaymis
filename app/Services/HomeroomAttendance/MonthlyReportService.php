<?php

namespace App\Services\HomeroomAttendance;

use App\Models\HomeroomAttendance\ActivityRecord;
use App\Models\HomeroomAttendance\AttendanceDate;
use App\Models\HomeroomAttendance\AttendanceRecord;
use App\Models\HomeroomAttendance\AttendanceSetting;
use App\Models\HomeroomAttendance\FlagAttendanceRecord;
use App\Models\HomeroomAttendance\MonthlyReport;
use App\Models\HomeroomAttendance\MonthlyReportLine;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Builds the monthly Record on Attendance and Punctuality for a section from
 * the Daily/Activity attendance logged that month, following CIM 7.0's
 * deduction rules.
 *
 * "Days Present" is a weighted figure — school days minus tardy/cutting/
 * unexcused-absence deductions — NOT reduced for excused absences. That
 * matches the one concrete example in the source form (an excused,
 * activity-related absence left "days present" unchanged) and the manual's
 * note that no deduction is imposed for infractions tied to an official
 * Special/Travel Order. If PSHS-CRC also wants *other* excused absences
 * (e.g. medical) to reduce days present while staying off the disciplinary
 * "unexcused" count, that would need a third excused sub-category — flagged
 * as an open question, not assumed here.
 */
class MonthlyReportService
{
    public function __construct(private RosterService $roster)
    {
    }

    public function generate(int $sectionId, int $schoolYearId, int $year, int $month): MonthlyReport
    {
        return DB::transaction(function () use ($sectionId, $schoolYearId, $year, $month) {
            $report = MonthlyReport::firstOrCreate(
                ['section_id' => $sectionId, 'year' => $year, 'month' => $month],
                ['school_year_id' => $schoolYearId, 'status' => 'draft'],
            );

            abort_if(
                $report->status !== 'draft',
                422,
                'This report has already been submitted and can no longer be regenerated.',
            );

            $start = Carbon::create($year, $month, 1)->startOfMonth();
            $end = $start->copy()->endOfMonth();

            $dateIds = AttendanceDate::where('section_id', $sectionId)
                ->whereBetween('date', [$start->toDateString(), $end->toDateString()])
                ->pluck('id');

            $schoolDaysCount = $dateIds->count();
            $report->school_days_count = $schoolDaysCount;
            $report->save();

            $recordsByStudent = AttendanceRecord::whereIn('homeroom_attendance_date_id', $dateIds)
                ->get()
                ->groupBy('student_id');

            $cuttingCountsByStudent = $this->cuttingCountsForMonth($sectionId, $start, $end);

            $deductions = AttendanceSetting::deductionPoints();
            $students = $this->roster->studentsForSection($sectionId, $schoolYearId);

            foreach ($students as $student) {
                $tally = $this->tally(
                    $recordsByStudent->get($student->id, collect()),
                    (int) ($cuttingCountsByStudent[$student->id] ?? 0),
                    $schoolDaysCount,
                    $deductions,
                );

                MonthlyReportLine::updateOrCreate(
                    ['homeroom_monthly_report_id' => $report->id, 'student_id' => $student->id],
                    $tally + ['remarks' => $tally['is_perfect_attendance'] ? 'Perfect Attendance' : null],
                );
            }

            // Drop lines for students no longer on this section's roster.
            $report->lines()->whereNotIn('student_id', $students->pluck('id'))->delete();

            return $report->load('lines.student');
        });
    }

    /**
     * The single place the CIM 7.0 Days Present formula lives — used by the
     * stored monthly report AND by the Daily Attendance grid's live check
     * against it, so the two can never drift apart.
     *
     * @param  Collection<int, AttendanceRecord>  $studentRecords  one student's homeroom records for the period
     * @param  int  $cutting  derived cutting incidents for the same period
     * @param  array{tardy: float, cutting: float, absence: float}  $deductions
     * @return array{days_present: float, excused_absences: int, unexcused_absences: int, cutting_count: int, tardy_count: int, inc_uniform_count: int, deduction_points: float, is_perfect_attendance: bool}
     */
    public function tally(Collection $studentRecords, int $cutting, int $schoolDaysCount, array $deductions): array
    {
        $excusedAbsences = $studentRecords->where('status', 'absent')->where('excused_status', 'excused')->count();
        $unexcusedAbsences = $studentRecords->where('status', 'absent')->where('excused_status', '!=', 'excused')->count();
        $tardy = $studentRecords->where('status', 'tardy')->count();
        $incUniform = $studentRecords->where('incomplete_uniform', true)->count();

        $deductionPoints = round(
            ($tardy * $deductions['tardy'])
            + ($cutting * $deductions['cutting'])
            + ($unexcusedAbsences * $deductions['absence']),
            2,
        );

        return [
            'days_present'          => max(0, round($schoolDaysCount - $deductionPoints, 2)),
            'excused_absences'      => $excusedAbsences,
            'unexcused_absences'    => $unexcusedAbsences,
            'cutting_count'         => $cutting,
            'tardy_count'           => $tardy,
            'inc_uniform_count'     => $incUniform,
            'deduction_points'      => $deductionPoints,
            'is_perfect_attendance' => $excusedAbsences === 0 && $unexcusedAbsences === 0 && $cutting === 0 && $tardy === 0 && $incUniform === 0,
        ];
    }

    /**
     * Cutting instances per student for the month — the union of two
     * signals, deduplicated by the underlying class_record_attendance_records
     * row so a single incident is never counted twice:
     *   1. Teacher-asserted: status = 'cut_class' (CIM 3.6/3.6.2 — only the
     *      subject teacher can witness this, set directly on the Class
     *      Record Attendance grid).
     *   2. Detected mismatch (secondary safety net): a subject's Absent
     *      record where the same date's Homeroom record says Present/Tardy
     *      — kept in case a teacher marks Absent without using the Cut Class
     *      status directly.
     * These two are already mutually exclusive per row (a row's status is
     * either 'cut_class' or 'absent', never both), so a plain UNION of the
     * two row-id sets can't double count — the DISTINCT on car.id is just
     * defensive.
     *
     * Counted the same way absences are: excused_status 'n_a' still counts
     * as unexcused for the deduction/tally until a slip resolves it.
     *
     * @return array<int, int> student_id => count
     */
    private function cuttingCountsForMonth(int $sectionId, Carbon $start, Carbon $end): array
    {
        return $this->cuttingIncidents($sectionId, $start, $end)
            ->groupBy('student_id')
            ->map(fn ($rows) => $rows->count())
            ->all();
    }

    /**
     * One row per cutting incident (student_id, date, car_id) in the range —
     * the per-date form of the counts above, used by the attendance grid to
     * mark the exact day.
     *
     * @return Collection<int, object{car_id:int, student_id:int, date:string}>
     */
    public function cuttingIncidents(int $sectionId, Carbon $start, Carbon $end): Collection
    {
        $assertedRows = DB::table('class_record_attendance_records as car')
            ->join('class_record_attendance_dates as cad', 'cad.id', '=', 'car.class_record_attendance_date_id')
            ->join('class_record_students as crs', 'crs.id', '=', 'car.class_record_student_id')
            ->join('class_record_quarters as crq', 'crq.id', '=', 'crs.class_record_quarter_id')
            ->join('class_records as cr', 'cr.id', '=', 'crq.class_record_id')
            ->where('cr.section_id', $sectionId)
            ->where('car.status', 'cut_class')
            ->where('car.excused_status', '!=', 'excused')
            ->whereBetween('cad.date', [$start->toDateString(), $end->toDateString()])
            ->select('car.id as car_id', 'crs.student_id', 'cad.date as date');

        $suspectedRows = DB::table('class_record_attendance_records as car')
            ->join('class_record_attendance_dates as cad', 'cad.id', '=', 'car.class_record_attendance_date_id')
            ->join('class_record_students as crs', 'crs.id', '=', 'car.class_record_student_id')
            ->join('homeroom_attendance_dates as had', function ($join) use ($sectionId) {
                $join->on('had.date', '=', 'cad.date')->where('had.section_id', '=', $sectionId);
            })
            ->join('homeroom_attendance_records as har', function ($join) {
                $join->on('har.homeroom_attendance_date_id', '=', 'had.id')
                    ->on('har.student_id', '=', 'crs.student_id');
            })
            ->where('car.status', 'absent')
            ->where('car.excused_status', '!=', 'excused')
            ->whereIn('har.status', ['present', 'tardy'])
            ->whereBetween('cad.date', [$start->toDateString(), $end->toDateString()])
            ->select('car.id as car_id', 'crs.student_id', 'cad.date as date');
        ActivityRecord::excludeAttended($suspectedRows);

        return DB::query()
            ->fromSub($assertedRows->union($suspectedRows), 'cutting_rows')
            ->select('car_id', 'student_id', 'date')
            ->get()
            ->unique('car_id')
            ->values();
    }

    /**
     * Informational Flag Ceremony / Retreat and Activity counts for the month, shown beside the report on screen.
     * Deliberately NOT stored and NOT part of the RAP formula or the printed QMS form: these events cover only
     * part of the day, so they never change days present or any deduction.
     *
     * @return array<int, array{flag_absent:int, flag_tardy:int, activity_absent:int}>  student_id => counts
     */
    public function eventTotals(int $sectionId, int $year, int $month): array
    {
        $start = Carbon::create($year, $month, 1)->startOfMonth()->toDateString();
        $end = Carbon::create($year, $month, 1)->endOfMonth()->toDateString();
        $out = [];
        $bump = function (int $studentId, string $key, int $by) use (&$out) {
            $out[$studentId] ??= ['flag_absent' => 0, 'flag_tardy' => 0, 'activity_absent' => 0];
            $out[$studentId][$key] += $by;
        };

        FlagAttendanceRecord::whereIn('status', ['absent', 'tardy'])
            ->whereHas('attendanceDate', fn ($q) => $q->where('section_id', $sectionId)->whereBetween('date', [$start, $end]))
            ->get(['student_id', 'status'])
            ->each(fn ($r) => $bump((int) $r->student_id, 'flag_'.$r->status, 1));

        ActivityRecord::where(fn ($q) => $q->where('am_status', 'absent')->orWhere('pm_status', 'absent'))
            ->whereHas('activityLog', fn ($q) => $q->where('section_id', $sectionId)->whereBetween('activity_date', [$start, $end]))
            ->with('activityLog')
            ->get()
            ->each(function (ActivityRecord $r) use ($bump) {
                if (($missed = $r->missedSessions()) > 0) {
                    $bump((int) $r->student_id, 'activity_absent', $missed);
                }
            });

        return $out;
    }

    public function submit(MonthlyReport $report, int $userId): MonthlyReport
    {
        abort_unless($report->status === 'draft', 422, 'Only a draft report can be submitted.');

        $report->update([
            'status'       => 'submitted',
            'submitted_by' => $userId,
            'submitted_at' => now(),
        ]);

        return $report;
    }

    /** The adviser withdraws their own submission before the coordinator approves it; remarks from earlier returns are kept. */
    public function cancelSubmission(MonthlyReport $report): MonthlyReport
    {
        abort_unless($report->status === 'submitted', 422, 'Only a submitted report that is not yet approved can be cancelled.');

        $report->update([
            'status'       => 'draft',
            'submitted_by' => null,
            'submitted_at' => null,
        ]);

        return $report;
    }

    public function approve(MonthlyReport $report, int $userId, ?string $remarks): MonthlyReport
    {
        abort_unless($report->status === 'submitted', 422, 'Only a submitted report can be approved.');

        $report->update([
            'status'               => 'approved',
            'approved_by'          => $userId,
            'approved_at'          => now(),
            'coordinator_remarks'  => $remarks,
        ]);

        return $report;
    }

    public function returnToDraft(MonthlyReport $report, string $remarks): MonthlyReport
    {
        abort_unless($report->status === 'submitted', 422, 'Only a submitted report can be returned.');

        $report->update([
            'status'              => 'draft',
            'submitted_by'        => null,
            'submitted_at'        => null,
            'coordinator_remarks' => $remarks,
        ]);

        return $report;
    }
}
