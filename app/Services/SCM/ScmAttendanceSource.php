<?php

namespace App\Services\SCM;

use App\Models\HomeroomAttendance\AttendanceCutExemption;
use App\Models\HomeroomAttendance\AttendanceSetting;
use Illuminate\Support\Facades\DB;

class ScmAttendanceSource
{
    /** @param list<int> $studentIds */
    public function forSection(int $sectionId, array $studentIds, string $start, string $end): array
    {
        $weights = AttendanceSetting::deductionPoints();
        $out = [];
        $bump = function (int $sid, string $month, string $key, int $n = 1) use (&$out): void {
            $out[$sid][$month] ??= ['ET' => 0, 'UT' => 0, 'ECC' => 0, 'UCC' => 0, 'EA' => 0, 'UA' => 0, 'inc_uniform' => 0, 'points' => 0.0];
            $out[$sid][$month][$key] += $n;
        };

        $rows = DB::table('homeroom_attendance_records as har')
            ->join('homeroom_attendance_dates as had', 'had.id', '=', 'har.homeroom_attendance_date_id')
            ->where('had.section_id', $sectionId)
            ->whereBetween('had.date', [$start, $end])
            ->whereIn('har.student_id', $studentIds)
            ->select('har.student_id', 'had.date', 'har.status', 'har.excused_status', 'har.incomplete_uniform')
            ->get();

        foreach ($rows as $r) {
            $month = substr((string) $r->date, 0, 7);
            $excused = $r->excused_status === 'excused';
            if ($r->status === 'tardy') {
                $bump($r->student_id, $month, $excused ? 'ET' : 'UT');
            } elseif ($r->status === 'absent') {
                $bump($r->student_id, $month, $excused ? 'EA' : 'UA');
            }
            if ($r->incomplete_uniform) {
                $bump($r->student_id, $month, 'inc_uniform');
            }
        }

        foreach ($this->cuttingRows($sectionId, $studentIds, $start, $end) as $r) {
            $bump($r->student_id, substr((string) $r->date, 0, 7), $r->excused ? 'ECC' : 'UCC');
        }

        foreach ($out as $sid => $months) {
            foreach ($months as $month => $c) {
                $out[$sid][$month]['points'] = round(
                    $c['UT'] * $weights['tardy'] + $c['UCC'] * $weights['cutting'] + $c['UA'] * $weights['absence'],
                    2,
                );
            }
        }

        return $out;
    }

    /**
     * The days behind each unexcused count, keyed "studentId|YYYY-MM|UT|UCC|UA" → sorted list of dates.
     * Mirrors forSection(): excused_status 'excused' is the only thing that keeps a day out.
     *
     * @param  list<int>  $studentIds
     * @return array<string,list<string>>
     */
    public function unexcusedDates(int $sectionId, array $studentIds, string $start, string $end): array
    {
        $out = [];
        $add = function (int $sid, string $date, string $cat) use (&$out): void {
            $out["{$sid}|".substr($date, 0, 7)."|{$cat}"][] = $date;
        };

        $rows = DB::table('homeroom_attendance_records as har')
            ->join('homeroom_attendance_dates as had', 'had.id', '=', 'har.homeroom_attendance_date_id')
            ->where('had.section_id', $sectionId)
            ->whereBetween('had.date', [$start, $end])
            ->whereIn('har.student_id', $studentIds)
            ->whereIn('har.status', ['tardy', 'absent'])
            ->where('har.excused_status', '!=', 'excused')
            ->select('har.student_id', 'had.date', 'har.status')
            ->get();
        foreach ($rows as $r) {
            $add((int) $r->student_id, (string) $r->date, $r->status === 'tardy' ? 'UT' : 'UA');
        }

        foreach ($this->cuttingRows($sectionId, $studentIds, $start, $end) as $r) {
            if (! $r->excused) {
                $add((int) $r->student_id, (string) $r->date, 'UCC');
            }
        }

        foreach ($out as $key => $dates) {
            $out[$key] = array_values(array_unique($dates));
            sort($out[$key]);
        }

        return $out;
    }

    /** Asserted cut_class rows (excused or not) ∪ suspected absent-but-present-in-homeroom rows (unexcused). */
    private function cuttingRows(int $sectionId, array $studentIds, string $start, string $end)
    {
        $asserted = DB::table('class_record_attendance_records as car')
            ->join('class_record_attendance_dates as cad', 'cad.id', '=', 'car.class_record_attendance_date_id')
            ->join('class_record_students as crs', 'crs.id', '=', 'car.class_record_student_id')
            ->join('class_record_quarters as crq', 'crq.id', '=', 'crs.class_record_quarter_id')
            ->join('class_records as cr', 'cr.id', '=', 'crq.class_record_id')
            ->where('cr.section_id', $sectionId)
            ->where('car.status', 'cut_class')
            ->whereIn('crs.student_id', $studentIds)
            ->whereBetween('cad.date', [$start, $end])
            ->selectRaw("car.id as car_id, crs.student_id, cad.date, (car.excused_status = 'excused') as excused");

        $suspected = DB::table('class_record_attendance_records as car')
            ->join('class_record_attendance_dates as cad', 'cad.id', '=', 'car.class_record_attendance_date_id')
            ->join('class_record_students as crs', 'crs.id', '=', 'car.class_record_student_id')
            ->join('homeroom_attendance_dates as had', function ($j) use ($sectionId) {
                $j->on('had.date', '=', 'cad.date')->where('had.section_id', '=', $sectionId);
            })
            ->join('homeroom_attendance_records as har', function ($j) {
                $j->on('har.homeroom_attendance_date_id', '=', 'had.id')->on('har.student_id', '=', 'crs.student_id');
            })
            ->where('car.status', 'absent')
            ->where('car.excused_status', '!=', 'excused')
            ->whereIn('har.status', ['present', 'tardy'])
            ->whereIn('crs.student_id', $studentIds)
            ->whereBetween('cad.date', [$start, $end])
            ->selectRaw('car.id as car_id, crs.student_id, cad.date, 0 as excused');
        AttendanceCutExemption::excludeFrom($suspected);
        \App\Models\HomeroomAttendance\ActivityRecord::excludeAttended($suspected);

        return DB::query()->fromSub($asserted->union($suspected), 'cut_rows')
            ->groupBy('car_id', 'student_id', 'date', 'excused')
            ->select('car_id', 'student_id', 'date', 'excused')
            ->get();
    }

    /** @return array{tardies:array<string,int>,absences:array<string,int>,cutting:array<string,int>} unexcused remarks, lowercased/trimmed, by frequency */
    public function reasonsForSection(int $sectionId, string $start, string $end): array
    {
        $out = ['tardies' => [], 'absences' => [], 'cutting' => []];
        $tally = function (string $kind, ?string $remark) use (&$out): void {
            $key = mb_strtolower(trim((string) $remark));
            if ($key !== '') {
                $out[$kind][$key] = ($out[$kind][$key] ?? 0) + 1;
            }
        };

        $rows = DB::table('homeroom_attendance_records as har')
            ->join('homeroom_attendance_dates as had', 'had.id', '=', 'har.homeroom_attendance_date_id')
            ->where('had.section_id', $sectionId)
            ->whereBetween('had.date', [$start, $end])
            ->whereIn('har.status', ['tardy', 'absent'])
            ->where('har.excused_status', '!=', 'excused')
            ->select('har.status', 'har.remarks')
            ->get();
        foreach ($rows as $r) {
            $tally($r->status === 'tardy' ? 'tardies' : 'absences', $r->remarks);
        }

        $cuts = DB::table('class_record_attendance_records as car')
            ->join('class_record_attendance_dates as cad', 'cad.id', '=', 'car.class_record_attendance_date_id')
            ->join('class_record_students as crs', 'crs.id', '=', 'car.class_record_student_id')
            ->join('class_record_quarters as crq', 'crq.id', '=', 'crs.class_record_quarter_id')
            ->join('class_records as cr', 'cr.id', '=', 'crq.class_record_id')
            ->where('cr.section_id', $sectionId)
            ->where('car.status', 'cut_class')
            ->where('car.excused_status', '!=', 'excused')
            ->whereBetween('cad.date', [$start, $end])
            ->pluck('car.remarks');
        foreach ($cuts as $remark) {
            $tally('cutting', $remark);
        }

        return $out;
    }
}
